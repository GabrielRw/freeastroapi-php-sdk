<?php

declare(strict_types=1);

namespace FreeAstroApi\Sdk\Tests\Unit;

use FreeAstroApi\Sdk\Exception\ConflictException;
use FreeAstroApi\Sdk\Exception\NotFoundException;
use FreeAstroApi\Sdk\Exception\ValidationException;
use FreeAstroApi\Sdk\Generator\Generator;
use FreeAstroApi\Sdk\Tests\Support\Factory;
use FreeAstroApi\Sdk\Tests\Support\QueueClient;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Runs the generator on the synthetic specs in tests/fixtures (the cross-SDK synthetic-spec.json and
 * PHP-specific generator-edge-cases.json), loads the output and exercises it against a mock client.
 */
final class GeneratorTest extends TestCase
{
    private const SHARED_NS = 'FreeAstroApi\\Sdk\\Tests\\Generated\\Shared';
    private const EDGE_NS = 'FreeAstroApi\\Sdk\\Tests\\Generated\\Edge';

    /** @var array<string, array<string, string>> namespace => generated files */
    private static array $generated = [];

    /**
     * @return array<string, mixed>
     */
    private static function loadSpec(string $path): array
    {
        $spec = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($spec);
        /** @var array<string, mixed> $spec */
        return $spec;
    }

    /**
     * @return array<string, string>
     */
    private static function generate(string $fixture, string $namespace): array
    {
        if (isset(self::$generated[$namespace])) {
            return self::$generated[$namespace];
        }
        $files = (new Generator(self::loadSpec(dirname(__DIR__) . "/fixtures/$fixture"), $namespace))->files();
        $dir = sys_get_temp_dir() . '/freeastro-php-generator-' . getmypid() . '/' . md5($namespace);
        foreach ($files as $relative => $contents) {
            $path = "$dir/$relative";
            if (!is_dir(dirname($path))) {
                mkdir(dirname($path), 0777, true);
            }
            file_put_contents($path, $contents);
        }
        spl_autoload_register(static function (string $class) use ($namespace, $dir): void {
            if (str_starts_with($class, $namespace . '\\')) {
                $file = $dir . '/' . str_replace('\\', '/', substr($class, strlen($namespace) + 1)) . '.php';
                if (is_file($file)) {
                    require $file;
                }
            }
        });

        return self::$generated[$namespace] = $files;
    }

    /**
     * @return object a generated resource instance
     */
    private static function resource(string $namespace, string $class, QueueClient $http): object
    {
        $sleeps = [];
        $fqcn = $namespace . '\\Resources\\' . $class;
        self::assertTrue(class_exists($fqcn), "$fqcn was not generated");

        return new $fqcn(Factory::transport($http, $sleeps, 0));
    }

    private static function call(object $resource, string $method, mixed ...$args): mixed
    {
        $callable = [$resource, $method];
        self::assertIsCallable($callable);

        return $callable(...$args);
    }

    public function testCommittedCodeMatchesTheVendoredSpec(): void
    {
        $root = dirname(__DIR__, 2);
        $files = (new Generator(self::loadSpec("$root/spec/freeastro.json")))->files();
        foreach ($files as $relative => $contents) {
            $message = "src/$relative is stale; run composer generate";
            self::assertStringEqualsFile("$root/src/$relative", $contents, $message);
        }
    }

    public function testSharedFixtureNamesAndTypes(): void
    {
        $files = self::generate('synthetic-spec.json', self::SHARED_NS);
        $schemas = $files['Schemas.php'];
        $things = $files['Resources/ThingsResource.php'];

        self::assertStringContainsString('@phpstan-type ThingInput array{', $schemas);
        self::assertStringContainsString('@phpstan-type ThingOutput array{', $schemas);
        self::assertStringContainsString('owner?: Record|null,', $schemas);
        self::assertStringContainsString('@phpstan-type ErrorResponse array{', $schemas);
        // Latest version keeps the plain name; v1 gets a suffix. 201 and vendor +json are typed.
        self::assertMatchesRegularExpression(
            '/@param ThingInput \$body.*?@return ThingOutput\s.*?function createV1\(/s',
            $things,
        );
        self::assertMatchesRegularExpression('/@return ThingOutput\s.*?function create\(/s', $things);
        self::assertMatchesRegularExpression('/@return Record\s.*?function item\(string \$thingId/s', $things);
        self::assertStringContainsString("'image/svg+xml, image/png'", $files['Resources/RenderResource.php']);
    }

    public function testSharedFixtureAcceptHeadersAndBodies(): void
    {
        self::generate('synthetic-spec.json', self::SHARED_NS);
        $http = new QueueClient(
            new Response(200, ['Content-Type' => 'image/svg+xml'], '<svg/>'),
            new Response(200, ['Content-Type' => 'application/pdf'], '%PDF'),
            new Response(200, ['Content-Type' => 'text/markdown'], '# Title'),
            new Response(200, ['Content-Type' => 'image/png'], "\x89PNG"),
            QueueClient::json(['thing_id' => 'a/b'], 201),
            QueueClient::json(['id' => '1', 'name' => 'n'], 200, ['Content-Type' => 'application/vnd.freeastro+json']),
        );
        $render = self::resource(self::SHARED_NS, 'RenderResource', $http);
        $docs = self::resource(self::SHARED_NS, 'DocsResource', $http);
        $things = self::resource(self::SHARED_NS, 'ThingsResource', $http);

        self::assertSame('<svg/>', self::call($render, 'svg', ['size' => 100]));
        self::assertSame('%PDF', self::call($docs, 'pdf', ['job_id' => 'j']));
        self::assertSame('# Title', self::call($docs, 'markdown'));
        self::assertSame("\x89PNG", self::call($render, 'png'));
        self::assertSame(['thing_id' => 'a/b'], self::call($things, 'item', 'a/b', ['lang' => 'fr']));
        self::assertSame(['id' => '1', 'name' => 'n'], self::call($things, 'create', ['name' => 'n']));

        self::assertSame(
            ['image/svg+xml', 'application/pdf', 'text/markdown', 'image/png', 'application/json', 'application/json'],
            array_map(static fn ($r) => $r->getHeaderLine('Accept'), $http->requests),
        );
        self::assertSame(
            'https://api.example.test/api/v1/things/item/a%2Fb?lang=fr',
            (string) $http->requests[4]->getUri(),
        );
    }

    public function testSharedFixtureDocumentedErrors(): void
    {
        self::generate('synthetic-spec.json', self::SHARED_NS);
        $http = new QueueClient(QueueClient::json(
            ['detail' => 'Report not ready', 'code' => 'not_ready', 'trace_id' => 't-1'],
            409,
        ));
        try {
            self::call(self::resource(self::SHARED_NS, 'DocsResource', $http), 'pdf', ['job_id' => 'j']);
            self::fail('Expected a ConflictException');
        } catch (ConflictException $e) {
            self::assertSame([409, 'not_ready', 't-1'], [$e->getStatusCode(), $e->getErrorCode(), $e->getRequestId()]);
            self::assertSame('FreeAstroAPI returned HTTP 409: Report not ready', $e->getMessage());
        }
    }

    public function testEdgeCaseTypes(): void
    {
        $files = self::generate('generator-edge-cases.json', self::EDGE_NS);
        $schemas = $files['Schemas.php'];
        $charts = $files['Resources/ChartsResource.php'];
        $things = $files['Resources/ThingsResource.php'];

        // Circular references are widened so PHPStan accepts the aliases.
        self::assertStringContainsString("children?: list<array<array-key, mixed>>,", $schemas);
        self::assertStringContainsString("beta?: array<array-key, mixed>,", $schemas);
        // allOf is merged, quoting and escaping are applied, keyword-named schemas are renamed.
        self::assertMatchesRegularExpression(
            "/@phpstan-type Combined array\\{.*?'x-weird key'\\?: int,.*?sign: string,/s",
            $schemas,
        );
        self::assertStringContainsString("@phpstan-type HouseSystem 'placidus'|'whole_sign'|'it\\'s'", $schemas);
        self::assertStringContainsString('@phpstan-type stringSchema string', $schemas);
        self::assertStringContainsString('...<string, mixed>', $schemas);
        self::assertStringContainsString('a literal *\/ is escaped.', $charts);
        self::assertStringNotContainsString('Second paragraph', $charts);
        // Shared path parameters and $ref parameters; deprecated v1 keeps a suffix.
        self::assertStringContainsString('public function get(string $chartId, array $query = [],', $charts);
        self::assertStringContainsString("lang?: 'en'|'fr'|null,", $charts);
        self::assertMatchesRegularExpression('/@deprecated.*?function computeV1\(/s', $charts);
        // An optional body before a required query stays positional, typed nullable.
        self::assertStringContainsString('public function search(?array $body, array $query,', $things);
        self::assertStringContainsString('@return list<Beta>', $things);
        self::assertStringContainsString('@return Combined|string', $files['Resources/ReportsResource.php']);
    }

    public function testEdgeCaseRuntime(): void
    {
        self::generate('generator-edge-cases.json', self::EDGE_NS);
        $http = new QueueClient(
            QueueClient::json(['id' => 'c1', 'planets' => []]),
            new Response(200, ['Content-Type' => 'text/markdown'], '# Summary'),
            QueueClient::json(['name' => 'Sun', 'longitude' => 1.5, 'sign' => 'aries']),
            new Response(204),
            new Response(200, ['Content-Type' => 'text/markdown; charset=utf-8'], '# Report 7'),
            QueueClient::json([['alpha' => []]], 201),
        );
        $charts = self::resource(self::EDGE_NS, 'ChartsResource', $http);
        $reports = self::resource(self::EDGE_NS, 'ReportsResource', $http);
        $things = self::resource(self::EDGE_NS, 'ThingsResource', $http);

        self::assertSame(['id' => 'c1', 'planets' => []], self::call($charts, 'get', 'c 1', ['include' => ['a', 'b']]));
        self::assertSame(
            'https://api.example.test/api/v1/charts/c%201?include=a&include=b',
            (string) $http->requests[0]->getUri(),
        );
        self::assertSame('# Summary', self::call($reports, 'summary', ['text' => 'x']));
        self::assertSame(
            ['name' => 'Sun', 'longitude' => 1.5, 'sign' => 'aries'],
            self::call($reports, 'summary', ['text' => 'x']),
        );
        self::assertSame('application/json, text/markdown', $http->requests[1]->getHeaderLine('Accept'));
        self::assertNull(self::call($things, 'get'));
        self::assertSame('# Report 7', self::call($reports, 'markdown', 7));
        self::assertSame('/api/v1/reports/7/markdown', $http->requests[4]->getUri()->getPath());
        self::assertSame([['alpha' => []]], self::call($things, 'search', null, ['q' => 'x', 'limit' => null]));
        self::assertSame('q=x', $http->requests[5]->getUri()->getQuery());
        self::assertSame('', (string) $http->requests[5]->getBody());
    }

    public function testEdgeCaseErrors(): void
    {
        self::generate('generator-edge-cases.json', self::EDGE_NS);
        $http = new QueueClient(
            QueueClient::json(
                ['error' => ['code' => 'chart_missing', 'message' => 'No such chart'], 'request_id' => 'r-9'],
                404,
            ),
            new Response(
                422,
                ['Content-Type' => 'application/problem+json'],
                '{"title":"Invalid","detail":"year out of range"}',
            ),
        );
        $charts = self::resource(self::EDGE_NS, 'ChartsResource', $http);
        try {
            self::call($charts, 'get', 'nope');
            self::fail('Expected a NotFoundException');
        } catch (NotFoundException $e) {
            self::assertSame(['chart_missing', 'r-9'], [$e->getErrorCode(), $e->getRequestId()]);
            self::assertSame('FreeAstroAPI returned HTTP 404: No such chart', $e->getMessage());
        }
        try {
            self::call($charts, 'computeV1', ['year' => 1, 'month' => 1, 'day' => 1]);
            self::fail('Expected a ValidationException');
        } catch (ValidationException $e) {
            self::assertSame('FreeAstroAPI returned HTTP 422: Invalid: year out of range', $e->getMessage());
        }
    }

    public function testUnsupportedRequestBodiesFail(): void
    {
        $spec = self::loadSpec(dirname(__DIR__) . '/fixtures/synthetic-spec.json');
        $spec['paths'] = ['/api/v1/upload/file' => ['post' => [
            'operationId' => 'v1_upload_file',
            'requestBody' => ['content' => ['multipart/form-data' => ['schema' => ['type' => 'object']]]],
            'responses' => ['200' => ['description' => 'OK']],
        ]]];
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('unsupported request content type multipart/form-data');
        new Generator($spec);
    }

    public function testNameClashesFail(): void
    {
        $spec = self::loadSpec(dirname(__DIR__) . '/fixtures/synthetic-spec.json');
        $op = ['responses' => ['200' => ['description' => 'OK']]];
        $spec['paths'] = [
            '/api/v1/a/b-c' => ['get' => ['operationId' => 'one'] + $op],
            '/api/v1/a/b_c' => ['get' => ['operationId' => 'two'] + $op],
        ];
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('name clash');
        new Generator($spec);
    }
}
