<?php

declare(strict_types=1);

namespace FreeAstroApi\Sdk\Tests\Unit;

use FreeAstroApi\Sdk\Exception\ConfigurationException;
use FreeAstroApi\Sdk\Exception\InvalidArgumentException;
use FreeAstroApi\Sdk\FreeAstro;
use FreeAstroApi\Sdk\RequestOptions;
use FreeAstroApi\Sdk\Internal\Transport;
use FreeAstroApi\Sdk\Tests\Support\Factory;
use FreeAstroApi\Sdk\Tests\Support\QueueClient;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Psr7\HttpFactory;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

final class ClientTest extends TestCase
{
    protected function tearDown(): void
    {
        putenv('FREEASTRO_API_KEY');
        putenv('FREEASTRO_BASE_URL');
        unset($_ENV['FREEASTRO_API_KEY']);
    }

    public function testSendsAuthAndDefaultHeaders(): void
    {
        $http = new QueueClient(QueueClient::json(['results' => []]));
        Factory::client($http)->geo->search(['q' => 'Paris']);

        $request = $http->last();
        self::assertSame('test-key', $request->getHeaderLine('x-api-key'));
        self::assertSame('freeastroapi-php/' . FreeAstro::VERSION, $request->getHeaderLine('User-Agent'));
        self::assertSame('application/json', $request->getHeaderLine('Accept'));
        self::assertFalse($request->hasHeader('Content-Type'));
    }

    public function testCustomHeadersCannotReplaceTheApiKey(): void
    {
        $http = new QueueClient(QueueClient::json([]), QueueClient::json([]));
        $factory = new HttpFactory();
        $client = new FreeAstro(
            apiKey: 'real-key',
            httpClient: $http,
            requestFactory: $factory,
            streamFactory: $factory,
            headers: ['X-Api-Key' => 'other', 'X-Tenant' => 'acme', 'user-agent' => 'my-app/1.0'],
        );
        $client->request('GET', '/api/v1/numerology/methods', options: new RequestOptions(
            headers: ['x-api-key' => 'per-request', 'X-Trace' => 'abc'],
        ));

        $request = $http->last();
        self::assertSame(['real-key'], $request->getHeader('x-api-key'));
        self::assertSame('acme', $request->getHeaderLine('X-Tenant'));
        self::assertSame('abc', $request->getHeaderLine('X-Trace'));
        self::assertSame('my-app/1.0', $request->getHeaderLine('User-Agent'));
        self::assertSame('https://api.freeastroapi.com/api/v1/numerology/methods', (string) $request->getUri());
    }

    public function testApiKeyAndBaseUrlFallBackToEnvironment(): void
    {
        putenv('FREEASTRO_API_KEY=env-key');
        putenv('FREEASTRO_BASE_URL=https://staging.example.test/');
        $http = new QueueClient(QueueClient::json([]));
        $factory = new HttpFactory();
        $client = new FreeAstro(httpClient: $http, requestFactory: $factory, streamFactory: $factory);
        $client->request('GET', '/api/v1/numerology/methods');

        self::assertSame('env-key', $http->last()->getHeaderLine('x-api-key'));
        self::assertSame('staging.example.test', $http->last()->getUri()->getHost());
    }

    public function testApiKeyFromEnvSuperglobal(): void
    {
        $_ENV['FREEASTRO_API_KEY'] = 'dotenv-key';
        $http = new QueueClient(QueueClient::json([]));
        $factory = new HttpFactory();
        (new FreeAstro(httpClient: $http, requestFactory: $factory, streamFactory: $factory))
            ->request('GET', '/x');

        self::assertSame('dotenv-key', $http->last()->getHeaderLine('x-api-key'));
    }

    public function testMissingApiKeyIsAConfigurationError(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('FREEASTRO_API_KEY');
        new FreeAstro(httpClient: new QueueClient());
    }

    public function testRejectsInvalidOptions(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new FreeAstro(apiKey: 'k', timeout: 0.0, httpClient: new QueueClient());
    }

    public function testRejectsNonHttpBaseUrl(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new FreeAstro(apiKey: 'k', baseUrl: 'ftp://example.test', httpClient: new QueueClient());
    }

    public function testCreatesAGuzzleClientWithTheTimeoutByDefault(): void
    {
        $client = new FreeAstro(apiKey: 'k', timeout: 5.0);
        $transport = (new ReflectionProperty(FreeAstro::class, 'transport'))->getValue($client);
        self::assertInstanceOf(Transport::class, $transport);
        $http = (new ReflectionProperty(Transport::class, 'httpClient'))->getValue($transport);
        self::assertInstanceOf(GuzzleClient::class, $http);
        self::assertSame(5.0, $http->getConfig('timeout'));
    }

    public function testGenericRequestDecodesJsonAndReturnsOtherBodiesAsText(): void
    {
        $http = new QueueClient(
            QueueClient::json(['ok' => true]),
            new \GuzzleHttp\Psr7\Response(200, ['Content-Type' => 'text/markdown'], '# Report'),
        );
        $client = Factory::client($http);

        self::assertSame(['ok' => true], $client->request('POST', '/api/v1/new', ['a' => 1], ['b' => 2]));
        self::assertSame('{"b":2}', (string) $http->last()->getBody());
        self::assertSame('https://api.example.test/api/v1/new?a=1', (string) $http->last()->getUri());
        self::assertSame('# Report', $client->request('GET', '/api/v1/report.md'));
    }

    public function testRequestRawReturnsThePsrResponse(): void
    {
        $http = new QueueClient(QueueClient::json(['ok' => true], 200, ['X-Request-Id' => 'req-1']));
        $response = Factory::client($http)->requestRaw('GET', '/api/v1/x');

        self::assertSame('req-1', $response->getHeaderLine('X-Request-Id'));
        self::assertSame('*/*', $http->last()->getHeaderLine('Accept'));
    }
}
