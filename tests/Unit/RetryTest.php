<?php

declare(strict_types=1);

namespace FreeAstroApi\Sdk\Tests\Unit;

use FreeAstroApi\Sdk\Exception\NetworkException;
use FreeAstroApi\Sdk\Exception\RateLimitException;
use FreeAstroApi\Sdk\Exception\ServerException;
use FreeAstroApi\Sdk\Internal\Transport;
use FreeAstroApi\Sdk\RequestOptions;
use FreeAstroApi\Sdk\Tests\Support\ConnectionFailed;
use FreeAstroApi\Sdk\Tests\Support\Factory;
use FreeAstroApi\Sdk\Tests\Support\QueueClient;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

final class RetryTest extends TestCase
{
    public function testGetIsRetriedWithExponentialBackoff(): void
    {
        $sleeps = [];
        $http = new QueueClient(new Response(503), new Response(500), QueueClient::json(['ok' => true]));
        $result = Factory::transport($http, $sleeps)->json('GET', '/api/v2/geo/search', [], ['q' => 'Paris']);

        self::assertSame(['ok' => true], $result);
        self::assertCount(3, $http->requests);
        self::assertSame([0.5, 1.0], $sleeps);
    }

    public function testRetryAfterIsHonoured(): void
    {
        $sleeps = [];
        $http = new QueueClient(new Response(429, ['Retry-After' => '3']), QueueClient::json([]));
        Factory::transport($http, $sleeps)->json('GET', '/x');

        self::assertSame([3.0], $sleeps);
    }

    public function testRetryAfterHttpDate(): void
    {
        $date = gmdate('D, d M Y H:i:s \G\M\T', time() + 5);
        $seconds = Transport::parseRetryAfter($date);
        self::assertNotNull($seconds);
        self::assertGreaterThanOrEqual(3.0, $seconds);
        self::assertLessThanOrEqual(5.0, $seconds);
        self::assertNull(Transport::parseRetryAfter('soon'));
    }

    public function testRetryAfterLongerThanTheMaximumIsNotShortened(): void
    {
        $sleeps = [];
        $http = new QueueClient(new Response(429, ['Retry-After' => '120']));
        try {
            Factory::transport($http, $sleeps)->json('GET', '/x');
            self::fail('Expected a RateLimitException');
        } catch (RateLimitException $e) {
            self::assertSame(120.0, $e->getRetryAfter());
            self::assertSame(429, $e->getStatusCode());
        }
        self::assertSame([], $sleeps);
        self::assertCount(1, $http->requests);
    }

    public function testGivesUpAfterMaxRetries(): void
    {
        $sleeps = [];
        $http = new QueueClient(new Response(502), new Response(502), new Response(502));
        $this->expectException(ServerException::class);
        try {
            Factory::transport($http, $sleeps, 2)->json('GET', '/x');
        } finally {
            self::assertCount(3, $http->requests);
        }
    }

    public function testPostIsNotRetriedByDefault(): void
    {
        $sleeps = [];
        $http = new QueueClient(new Response(503));
        $this->expectException(ServerException::class);
        try {
            Factory::transport($http, $sleeps)->json('POST', '/x', body: ['a' => 1]);
        } finally {
            self::assertCount(1, $http->requests);
        }
    }

    public function testPostIsRetriedWithAnIdempotencyKeyOrExplicitOptIn(): void
    {
        $sleeps = [];
        $http = new QueueClient(new Response(503), QueueClient::json([]), new Response(429), QueueClient::json([]));
        $transport = Factory::transport($http, $sleeps);
        $transport->json('POST', '/x', body: ['a' => 1], options: new RequestOptions(idempotencyKey: 'k1'));
        $transport->json('POST', '/x', body: ['a' => 1], options: new RequestOptions(retry: true));

        self::assertCount(4, $http->requests);
        self::assertSame('{"a":1}', (string) $http->requests[1]->getBody());
        self::assertSame('k1', $http->requests[1]->getHeaderLine('Idempotency-Key'));
    }

    public function testRetriesCanBeDisabledPerRequest(): void
    {
        $sleeps = [];
        $http = new QueueClient(new Response(503));
        $this->expectException(ServerException::class);
        Factory::transport($http, $sleeps)->json('GET', '/x', options: new RequestOptions(retry: false));
    }

    public function testNonRetryableStatusIsNotRetried(): void
    {
        $sleeps = [];
        $http = new QueueClient(new Response(501));
        $this->expectException(ServerException::class);
        try {
            Factory::transport($http, $sleeps)->json('GET', '/x');
        } finally {
            self::assertCount(1, $http->requests);
        }
    }

    public function testNetworkErrorsAreRetriedThenWrapped(): void
    {
        $sleeps = [];
        $request = new Request('GET', 'https://api.example.test/x');
        $http = new QueueClient(new ConnectionFailed($request), new ConnectionFailed($request));
        try {
            Factory::transport($http, $sleeps, 1)->json('GET', '/x');
            self::fail('Expected a NetworkException');
        } catch (NetworkException $e) {
            self::assertInstanceOf(ConnectionFailed::class, $e->getPrevious());
            self::assertStringContainsString('Connection refused', $e->getMessage());
        }
        self::assertSame([0.5], $sleeps);
    }

    public function testClientLevelMaxRetries(): void
    {
        $http = new QueueClient(new Response(503, ['Retry-After' => '0']), new Response(503, ['Retry-After' => '0']));
        $this->expectException(ServerException::class);
        try {
            Factory::client($http, 1)->geo->search(['q' => 'Paris']);
        } finally {
            self::assertCount(2, $http->requests);
        }
    }
}
