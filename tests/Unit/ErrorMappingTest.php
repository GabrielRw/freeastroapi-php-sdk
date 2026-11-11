<?php

declare(strict_types=1);

namespace FreeAstroApi\Sdk\Tests\Unit;

use FreeAstroApi\Sdk\Exception\ApiException;
use FreeAstroApi\Sdk\Exception\AuthenticationException;
use FreeAstroApi\Sdk\Exception\ConflictException;
use FreeAstroApi\Sdk\Exception\NotFoundException;
use FreeAstroApi\Sdk\Exception\PermissionDeniedException;
use FreeAstroApi\Sdk\Exception\RateLimitException;
use FreeAstroApi\Sdk\Exception\ServerException;
use FreeAstroApi\Sdk\Exception\ValidationException;
use FreeAstroApi\Sdk\Tests\Support\Factory;
use FreeAstroApi\Sdk\Tests\Support\QueueClient;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ErrorMappingTest extends TestCase
{
    /**
     * @return iterable<string, array{int, class-string<ApiException>}>
     */
    public static function statuses(): iterable
    {
        yield '400' => [400, ValidationException::class];
        yield '401' => [401, AuthenticationException::class];
        yield '403' => [403, PermissionDeniedException::class];
        yield '404' => [404, NotFoundException::class];
        yield '409' => [409, ConflictException::class];
        yield '418' => [418, ApiException::class];
        yield '422' => [422, ValidationException::class];
        yield '429' => [429, RateLimitException::class];
        yield '500' => [500, ServerException::class];
        yield '503' => [503, ServerException::class];
    }

    /**
     * @param class-string<ApiException> $class
     */
    #[DataProvider('statuses')]
    public function testStatusMapsToException(int $status, string $class): void
    {
        $http = new QueueClient(QueueClient::json(
            ['detail' => 'Something is wrong', 'code' => 'E_TEST'],
            $status,
            ['X-Request-Id' => 'req-42'],
        ));
        try {
            Factory::client($http, 0)->geo->search(['q' => 'Paris']);
            self::fail('Expected an exception');
        } catch (ApiException $e) {
            self::assertSame($class, $e::class);
            self::assertSame($status, $e->getStatusCode());
            self::assertSame($status, $e->getCode());
            self::assertSame("FreeAstroAPI returned HTTP $status: Something is wrong", $e->getMessage());
            self::assertSame('E_TEST', $e->getErrorCode());
            self::assertSame('req-42', $e->getRequestId());
            self::assertSame('{"detail":"Something is wrong","code":"E_TEST"}', $e->getBody());
            self::assertSame(['detail' => 'Something is wrong', 'code' => 'E_TEST'], $e->getDetails());
            self::assertNotNull($e->getRequest());
        }
    }

    public function testFastApiValidationErrors(): void
    {
        $body = ['detail' => [
            ['loc' => ['body', 'year'], 'msg' => 'Field required', 'type' => 'missing'],
            ['loc' => ['body', 'month'], 'msg' => 'Input should be a valid integer', 'type' => 'int_parsing'],
        ]];
        $http = new QueueClient(QueueClient::json($body, 422));
        try {
            Factory::client($http)->request('POST', '/api/v1/natal/calculate', body: ['day' => 1]);
            self::fail('Expected a ValidationException');
        } catch (ValidationException $e) {
            self::assertSame(
                'FreeAstroAPI returned HTTP 422: body.year: Field required; '
                . 'body.month: Input should be a valid integer',
                $e->getMessage(),
            );
            self::assertSame(['body', 'year'], $e->getErrors()[0]['loc']);
            self::assertSame('missing', $e->getErrors()[0]['type']);
        }
    }

    public function testErrorResponseObjectAndTraceId(): void
    {
        $http = new QueueClient(QueueClient::json(
            ['error' => ['code' => 'quota_exceeded', 'message' => 'Daily quota exceeded'], 'trace_id' => 't-1'],
            429,
        ));
        try {
            Factory::client($http, 0)->geo->search(['q' => 'Paris']);
            self::fail('Expected a RateLimitException');
        } catch (RateLimitException $e) {
            self::assertSame('FreeAstroAPI returned HTTP 429: Daily quota exceeded', $e->getMessage());
            self::assertSame('quota_exceeded', $e->getErrorCode());
            self::assertSame('t-1', $e->getRequestId());
            self::assertNull($e->getRetryAfter());
        }
    }

    public function testGatewayErrorResponse(): void
    {
        $http = new QueueClient(QueueClient::json(
            ['error' => 'rate_limited', 'detail' => 'Too many requests', 'retry_after_ms' => 60000],
            429,
        ));
        try {
            Factory::client($http)->geo->search(['q' => 'Paris']);
            self::fail('Expected a RateLimitException');
        } catch (RateLimitException $e) {
            self::assertSame('FreeAstroAPI returned HTTP 429: Too many requests', $e->getMessage());
            self::assertSame('rate_limited', $e->getErrorCode());
            self::assertSame(60.0, $e->getRetryAfter());
        }
        self::assertCount(1, $http->requests);
    }

    public function testRouteErrorResponseWithADetailObject(): void
    {
        $http = new QueueClient(QueueClient::json(
            ['detail' => ['error' => 'city_not_found', 'message' => 'No city matches "Atlantis"', 'q' => 'Atlantis']],
            404,
        ));
        try {
            Factory::client($http)->geo->search(['q' => 'Atlantis']);
            self::fail('Expected a NotFoundException');
        } catch (NotFoundException $e) {
            self::assertSame('FreeAstroAPI returned HTTP 404: No city matches "Atlantis"', $e->getMessage());
            self::assertSame('city_not_found', $e->getErrorCode());
        }
    }

    public function testProblemJson(): void
    {
        $http = new QueueClient(new Response(
            409,
            ['Content-Type' => 'application/problem+json'],
            '{"type":"about:blank","title":"Conflict","status":409,"detail":"Report not ready"}',
        ));
        try {
            Factory::client($http)->natal->report('job-1');
            self::fail('Expected a ConflictException');
        } catch (ConflictException $e) {
            self::assertSame('FreeAstroAPI returned HTTP 409: Conflict: Report not ready', $e->getMessage());
        }
    }

    public function testNonJsonErrorBodyFallsBackToReasonPhrase(): void
    {
        $http = new QueueClient(new Response(502, ['Content-Type' => 'text/html'], '<html>Bad gateway</html>'));
        try {
            Factory::client($http, 0)->geo->search(['q' => 'Paris']);
            self::fail('Expected a ServerException');
        } catch (ServerException $e) {
            self::assertSame('FreeAstroAPI returned HTTP 502: Bad Gateway', $e->getMessage());
            self::assertNull($e->getDetails());
            self::assertSame('<html>Bad gateway</html>', $e->getBody());
            self::assertNull($e->getRequestId());
        }
    }
}
