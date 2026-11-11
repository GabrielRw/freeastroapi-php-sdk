<?php

declare(strict_types=1);

namespace FreeAstroApi\Sdk\Tests\Contract;

use FreeAstroApi\Sdk\Exception\ApiException;
use FreeAstroApi\Sdk\FreeAstro;
use FreeAstroApi\Sdk\Operations;
use FreeAstroApi\Sdk\Tests\Support\Accessor;
use GuzzleHttp\Client;
use GuzzleHttp\Psr7\HttpFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use ReflectionMethod;

/**
 * Contract tests: every SDK method against a Stoplight Prism mock of spec/freeastro.json.
 *
 * Prism validates each request (path, query, headers, JSON body) against the spec and reports
 * mismatches in an `sl-violations` header, so a passing run means the SDK builds requests the API
 * accepts. Request values are the minimal valid requests from `scripts/spec_sync.py samples`.
 *
 *     python3 scripts/with_prism.py -- vendor/bin/phpunit --testsuite contract
 *     PRISM_URL=http://127.0.0.1:4010 vendor/bin/phpunit --testsuite contract
 */
#[Group('contract')]
final class ContractTest extends TestCase
{
    /** @var array<string, array{path_params: array<string, mixed>, query: array<string, mixed>, body?: mixed}>|null */
    private static ?array $samples = null;

    private static ?ResponseInterface $lastResponse = null;

    protected function setUp(): void
    {
        if (self::prismUrl() === null) {
            self::markTestSkipped('set PRISM_URL (or run scripts/with_prism.py) for contract tests');
        }
    }

    private static function prismUrl(): ?string
    {
        $url = getenv('PRISM_URL');

        return is_string($url) && $url !== '' ? $url : null;
    }

    /**
     * @return array<string, array{path_params: array<string, mixed>, query: array<string, mixed>, body?: mixed}>
     */
    private static function samples(): array
    {
        if (self::$samples === null) {
            $root = dirname(__DIR__, 2);
            $command = sprintf(
                '%s %s samples %s',
                escapeshellarg(getenv('PYTHON') ?: 'python3'),
                escapeshellarg("$root/scripts/spec_sync.py"),
                escapeshellarg("$root/spec/freeastro.json"),
            );
            $output = shell_exec($command);
            self::assertIsString($output, 'spec_sync.py samples failed');
            $decoded = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
            $objects = json_decode($output, false, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($decoded);
            self::assertInstanceOf(\stdClass::class, $objects);
            foreach ($decoded as $id => $sample) {
                self::assertIsArray($sample);
                $original = $objects->{$id};
                self::assertInstanceOf(\stdClass::class, $original);
                if (property_exists($original, 'body')) {
                    $sample['body'] = self::objectsToArrays($original->body);
                }
                $decoded[$id] = $sample;
            }
            /** @var array<string, array{path_params: array<string, mixed>, query: array<string, mixed>, body?: mixed}> $decoded */
            self::$samples = $decoded;
        }

        return self::$samples;
    }

    private static function client(): FreeAstro
    {
        $recording = new class (new Client(['timeout' => 30])) implements ClientInterface {
            public function __construct(private readonly Client $inner)
            {
            }

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                return ContractTest::record($this->inner->sendRequest($request));
            }
        };
        $factory = new HttpFactory();

        return new FreeAstro(
            apiKey: 'contract-test-key',
            baseUrl: self::prismUrl() ?? '',
            maxRetries: 0,
            httpClient: $recording,
            requestFactory: $factory,
            streamFactory: $factory,
        );
    }

    private static function lastResponse(): ?ResponseInterface
    {
        return self::$lastResponse;
    }

    /** @internal */
    public static function record(ResponseInterface $response): ResponseInterface
    {
        self::$lastResponse = $response;

        return $response;
    }

    public function testEveryOperationHasASample(): void
    {
        $ids = array_keys(self::samples());
        sort($ids);
        $expected = array_keys(Operations::ALL);
        sort($expected);
        self::assertSame($expected, $ids);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function operations(): iterable
    {
        foreach (Operations::ALL as $id => $info) {
            yield implode('.', $info['accessor']) => [$id];
        }
    }

    #[DataProvider('operations')]
    public function testOperation(string $id): void
    {
        $info = Operations::ALL[$id];
        $sample = self::samples()[$id];
        $accessor = $info['accessor'];
        $method = array_pop($accessor);
        $target = Accessor::resolve(self::client(), $accessor);
        $reflection = new ReflectionMethod($target, $method);
        $args = array_values($sample['path_params']);
        if ($info['hasBody']) {
            $body = $sample['body'] ?? [];
            $args[] = $body instanceof \stdClass ? [] : $body;
        }
        if ($reflection->getNumberOfParameters() > count($args) + 1) {
            $args[] = $sample['query'];
        }

        self::$lastResponse = null;
        try {
            $result = $reflection->invokeArgs($target, $args);
        } catch (ApiException $e) {
            // Prism validates the request, then cannot serialise schemaless image bodies
            // (image/svg+xml, image/png without a schema or example) and answers 500.
            if ($e->getStatusCode() === 500 && str_contains($e->getBody(), 'Cannot find serializer')) {
                self::assertSame([], self::requestViolations($e->getResponse()));

                return;
            }
            self::fail(sprintf(
                "%s %s failed: %s\nviolations: %s",
                $info['method'],
                $info['path'],
                $e->getMessage(),
                $e->getResponse()->getHeaderLine('sl-violations') ?: '-',
            ));
        }

        $response = self::lastResponse();
        self::assertInstanceOf(ResponseInterface::class, $response);
        self::assertSame([], self::requestViolations($response));
        self::assertLessThan(300, $response->getStatusCode());

        $returnType = $reflection->getReturnType();
        $native = $returnType instanceof \ReflectionNamedType ? $returnType->getName() : 'mixed';
        if ($native === 'string') {
            self::assertIsString($result);
        } elseif ($native === 'array') {
            self::assertIsArray($result);
        }
    }

    /**
     * Only request violations are the SDK's fault; Prism also flags its own mock bodies when a
     * recursive response schema is cut short.
     *
     * @return list<mixed>
     */
    private static function requestViolations(ResponseInterface $response): array
    {
        $header = $response->getHeaderLine('sl-violations');
        if ($header === '') {
            return [];
        }
        $violations = json_decode($header, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($violations);

        return array_values(array_filter(
            $violations,
            static fn ($v): bool => is_array($v) && is_array($v['location'] ?? null)
                && ($v['location'][0] ?? null) === 'request',
        ));
    }

    /**
     * Samples are decoded as objects so that an empty JSON object stays `{}` (PHP's `[]` would
     * encode as a JSON array); non-empty objects become arrays as SDK users write them.
     */
    private static function objectsToArrays(mixed $value): mixed
    {
        if ($value instanceof \stdClass) {
            $vars = get_object_vars($value);

            return $vars === [] ? $value : array_map([self::class, 'objectsToArrays'], $vars);
        }

        return is_array($value) ? array_map([self::class, 'objectsToArrays'], $value) : $value;
    }
}
