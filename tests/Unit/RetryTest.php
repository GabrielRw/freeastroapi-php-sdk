<?php

declare(strict_types=1);

namespace FreeAstroApi\Sdk\Tests\Unit;

use FreeAstroApi\Sdk\Exception\ApiException;
use FreeAstroApi\Sdk\Exception\NetworkException;
use FreeAstroApi\Sdk\Exception\NotFoundException;
use FreeAstroApi\Sdk\Exception\RateLimitException;
use FreeAstroApi\Sdk\Exception\ServerException;
use FreeAstroApi\Sdk\Exception\ValidationException;
use FreeAstroApi\Sdk\Internal\Transport;
use FreeAstroApi\Sdk\Operations;
use FreeAstroApi\Sdk\RequestOptions;
use FreeAstroApi\Sdk\RetryPolicy;
use FreeAstroApi\Sdk\Tests\Support\ConnectionFailed;
use FreeAstroApi\Sdk\Tests\Support\Factory;
use FreeAstroApi\Sdk\Tests\Support\QueueClient;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RetryTest extends TestCase
{
    private const BIRTH = ['year' => 1990, 'month' => 6, 'day' => 15, 'hour' => 14, 'minute' => 30, 'city' => 'Paris'];

    public function testEverySideEffectingOperationExists(): void
    {
        self::assertCount(7, RetryPolicy::SIDE_EFFECTING_OPERATIONS);
        foreach (RetryPolicy::SIDE_EFFECTING_OPERATIONS as $id) {
            self::assertArrayHasKey($id, Operations::ALL);
        }
    }

    public function testGetIsRetriedWithExponentialBackoff(): void
    {
        $sleeps = [];
        $http = new QueueClient(new Response(503), new Response(500), QueueClient::json(['ok' => true]));
        $result = Factory::transport($http, $sleeps)->json('GET', '/api/v2/geo/search', [], ['q' => 'Paris']);

        self::assertSame(['ok' => true], $result);
        self::assertCount(3, $http->requests);
        self::assertSame([0.5, 1.0], $sleeps);
    }

    public function testBackoffUsesFullJitterAndIsCappedAtEightSeconds(): void
    {
        $sleeps = [];
        $http = new QueueClient(...array_fill(0, 7, new Response(503)));
        try {
            Factory::transport($http, $sleeps, 6)->json('GET', '/x');
            self::fail('Expected a ServerException');
        } catch (ServerException) {
        }
        self::assertSame([0.5, 1.0, 2.0, 4.0, 8.0, 8.0], $sleeps);

        $sleeps = [];
        $http = new QueueClient(new Response(503), new Response(503), QueueClient::json([]));
        Factory::transport($http, $sleeps, 2, 0.25)->json('GET', '/x');
        self::assertSame([0.125, 0.25], $sleeps);
    }

    public function testRetryAfterIsHonoured(): void
    {
        $sleeps = [];
        $http = new QueueClient(new Response(429, ['Retry-After' => '3']), QueueClient::json([]));
        Factory::transport($http, $sleeps)->json('GET', '/x');

        self::assertSame([3.0], $sleeps);
    }

    public function testRetryAfterLongerThanTheBackoffCapIsStillHonoured(): void
    {
        $sleeps = [];
        $http = new QueueClient(new Response(503, ['Retry-After' => '20']), QueueClient::json([]));
        Factory::transport($http, $sleeps)->json('GET', '/x');

        self::assertSame([20.0], $sleeps);
    }

    public function testRetryAfterMsInTheErrorBodyIsHonoured(): void
    {
        $sleeps = [];
        $http = new QueueClient(
            QueueClient::json(['error' => 'rate_limited', 'detail' => 'Slow down', 'retry_after_ms' => 1500], 429),
            QueueClient::json([]),
        );
        Factory::transport($http, $sleeps)->json('GET', '/x');

        self::assertSame([1.5], $sleeps);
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

    public function testRetryAfterLongerThanThirtySecondsThrowsWithoutWaiting(): void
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

    public function testRetryAfterMsLongerThanThirtySecondsThrowsWithoutWaiting(): void
    {
        $sleeps = [];
        $http = new QueueClient(QueueClient::json(['error' => 'rate_limited', 'retry_after_ms' => 45000], 429));
        try {
            Factory::transport($http, $sleeps)->json('POST', '/x', body: ['a' => 1]);
            self::fail('Expected a RateLimitException');
        } catch (RateLimitException $e) {
            self::assertSame(45.0, $e->getRetryAfter());
            self::assertSame('rate_limited', $e->getErrorCode());
        }
        self::assertSame([], $sleeps);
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

    public function testRateLimitedPostIsRetried(): void
    {
        $sleeps = [];
        $http = new QueueClient(new Response(429), new Response(429), QueueClient::json(['ok' => true]));
        $result = Factory::transport($http, $sleeps)
            ->json('POST', '/api/v1/natal/calculate', body: self::BIRTH, operationId: 'v1_natal_calculate');

        self::assertSame(['ok' => true], $result);
        self::assertCount(3, $http->requests);
        $body = '{"year":1990,"month":6,"day":15,"hour":14,"minute":30,"city":"Paris"}';
        self::assertSame($body, (string) $http->requests[2]->getBody());
    }

    public function testCalculationPostIsRetriedOnServerErrors(): void
    {
        $sleeps = [];
        $http = new QueueClient(new Response(503), new Response(504), QueueClient::json(['ok' => true]));
        $result = Factory::transport($http, $sleeps)
            ->json('POST', '/api/v2/vedic/panchang', body: self::BIRTH, operationId: 'v2_vedic_panchang');

        self::assertSame(['ok' => true], $result);
        self::assertSame([0.5, 1.0], $sleeps);
    }

    /** @return iterable<string, array{string, string}> */
    public static function sideEffectingOperations(): iterable
    {
        foreach (RetryPolicy::SIDE_EFFECTING_OPERATIONS as $id) {
            yield $id => [$id, Operations::ALL[$id]['path']];
        }
    }

    #[DataProvider('sideEffectingOperations')]
    public function testSideEffectingOperationIsNotRetriedOnServerErrorsWithoutAKey(string $id, string $path): void
    {
        $sleeps = [];
        $http = new QueueClient(new Response(503));
        try {
            Factory::transport($http, $sleeps)->json('POST', $path, body: ['message' => 'hi'], operationId: $id);
            self::fail('Expected a ServerException');
        } catch (ServerException $e) {
            self::assertSame(503, $e->getStatusCode());
        }
        self::assertCount(1, $http->requests);
        self::assertSame([], $sleeps);
    }

    public function testSideEffectingOperationIsRetriedWithAnIdempotencyKey(): void
    {
        $sleeps = [];
        $http = new QueueClient(new Response(503), QueueClient::json(['answer' => 'ok']));
        $result = Factory::transport($http, $sleeps)->json(
            'POST',
            '/api/v2/vedic/chat',
            body: ['message' => 'hi'],
            options: new RequestOptions(idempotencyKey: 'chat-1'),
            operationId: 'v2_vedic_chat',
        );

        self::assertSame(['answer' => 'ok'], $result);
        self::assertCount(2, $http->requests);
        self::assertSame('chat-1', $http->requests[0]->getHeaderLine('Idempotency-Key'));
        self::assertSame('chat-1', $http->requests[1]->getHeaderLine('Idempotency-Key'));
    }

    public function testSideEffectingOperationIsRetriedWithAnIdempotencyKeyHeaderOrExplicitOptIn(): void
    {
        $sleeps = [];
        $http = new QueueClient(new Response(502), QueueClient::json([]), new Response(500), QueueClient::json([]));
        $transport = Factory::transport($http, $sleeps);
        $transport->json(
            'POST',
            '/api/v2/western/chat',
            body: ['message' => 'hi'],
            options: new RequestOptions(headers: ['idempotency-key' => 'chat-2']),
            operationId: 'v2_western_chat',
        );
        $transport->json(
            'POST',
            '/api/v1/natal/calculate',
            body: self::BIRTH,
            options: new RequestOptions(retry: true),
            operationId: 'v1_natal_calculate',
        );

        self::assertCount(4, $http->requests);
    }

    public function testSideEffectingOperationNetworkErrorsAreNotRetriedWithoutAKey(): void
    {
        $sleeps = [];
        $request = new Request('POST', 'https://api.example.test/api/v1/ai/generate');
        $http = new QueueClient(new ConnectionFailed($request));
        $this->expectException(NetworkException::class);
        try {
            Factory::transport($http, $sleeps)
                ->json('POST', '/api/v1/ai/generate', body: [], operationId: 'v1_ai_generate');
        } finally {
            self::assertCount(1, $http->requests);
        }
    }

    public function testGeneratedMethodsPassTheirOperationId(): void
    {
        // Retry-After: 0 keeps the real sleep instant.
        $http = new QueueClient(new Response(503, ['Retry-After' => '0']));
        try {
            Factory::client($http)->vedic->chat(['message' => 'hi']);
            self::fail('Expected a ServerException');
        } catch (ServerException) {
        }
        self::assertCount(1, $http->requests);

        $http = new QueueClient(new Response(503, ['Retry-After' => '0']), QueueClient::json(['ok' => true]));
        self::assertSame(['ok' => true], Factory::client($http)->vedic->panchang(self::BIRTH));
        self::assertCount(2, $http->requests);
    }

    public function testGenericRequestsToSideEffectingPathsFollowTheSamePolicy(): void
    {
        $http = new QueueClient(new Response(503, ['Retry-After' => '0']));
        try {
            Factory::client($http)->request('POST', '/api/v2/vedic/chat/', body: ['message' => 'hi']);
            self::fail('Expected a ServerException');
        } catch (ServerException) {
        }
        self::assertCount(1, $http->requests);
        self::assertTrue(RetryPolicy::isSideEffecting(null, 'post', '/api/v1/natal/calculate?include_minor=true'));
        self::assertFalse(RetryPolicy::isSideEffecting(null, 'GET', '/api/v1/natal/calculate'));
        self::assertFalse(RetryPolicy::isSideEffecting(null, 'POST', '/api/v2/vedic/panchang'));

        $http = new QueueClient(new Response(503, ['Retry-After' => '0']), QueueClient::json([]));
        Factory::client($http)->request('POST', '/api/v1/example', body: ['a' => 1]);
        self::assertCount(2, $http->requests);
    }

    public function testRetriesCanBeDisabledPerRequest(): void
    {
        $sleeps = [];
        $http = new QueueClient(new Response(429));
        $this->expectException(RateLimitException::class);
        try {
            Factory::transport($http, $sleeps)->json('GET', '/x', options: new RequestOptions(retry: false));
        } finally {
            self::assertCount(1, $http->requests);
        }
    }

    public function testMaxRetriesCanBeOverriddenPerRequest(): void
    {
        $sleeps = [];
        $http = new QueueClient(new Response(503), new Response(503), new Response(503), new Response(503));
        try {
            Factory::transport($http, $sleeps)->json('GET', '/x', options: new RequestOptions(maxRetries: 3));
            self::fail('Expected a ServerException');
        } catch (ServerException) {
        }
        self::assertCount(4, $http->requests);
    }

    /** @return iterable<string, array{int, class-string<ApiException>}> */
    public static function nonRetryableStatuses(): iterable
    {
        yield '400' => [400, ValidationException::class];
        yield '404' => [404, NotFoundException::class];
        yield '409' => [409, \FreeAstroApi\Sdk\Exception\ConflictException::class];
        yield '422' => [422, ValidationException::class];
        yield '501' => [501, ServerException::class];
    }

    /** @param class-string<ApiException> $class */
    #[DataProvider('nonRetryableStatuses')]
    public function testNonRetryableStatusIsNotRetried(int $status, string $class): void
    {
        $sleeps = [];
        $http = new QueueClient(new Response($status, ['Retry-After' => '1']));
        $this->expectException($class);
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
