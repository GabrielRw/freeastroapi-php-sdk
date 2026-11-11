<?php

declare(strict_types=1);

namespace FreeAstroApi\Sdk\Tests\Unit;

use FreeAstroApi\Sdk\Exception\InvalidArgumentException;
use FreeAstroApi\Sdk\Exception\UnexpectedResponseException;
use FreeAstroApi\Sdk\RequestOptions;
use FreeAstroApi\Sdk\Tests\Support\Factory;
use FreeAstroApi\Sdk\Tests\Support\QueueClient;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

final class ResourcesTest extends TestCase
{
    public function testBodyCallSendsJson(): void
    {
        $http = new QueueClient(QueueClient::json(['planets' => []]));
        $chart = Factory::client($http)->natal->calculate([
            'year' => 1990,
            'month' => 6,
            'day' => 15,
            'hour' => 14,
            'minute' => 30,
            'city' => 'Paris',
            'lat' => 48.0,
        ]);

        self::assertSame(['planets' => []], $chart);
        $request = $http->last();
        self::assertSame('POST', $request->getMethod());
        self::assertSame('https://api.example.test/api/v1/natal/calculate', (string) $request->getUri());
        self::assertSame('application/json', $request->getHeaderLine('Content-Type'));
        self::assertSame(
            '{"year":1990,"month":6,"day":15,"hour":14,"minute":30,"city":"Paris","lat":48.0}',
            (string) $request->getBody(),
        );
    }

    public function testQueryCallEncodesParameters(): void
    {
        $http = new QueueClient(QueueClient::json(['results' => [['name' => 'Paris']]]));
        $cities = Factory::client($http)->geo->search(['q' => 'São Paulo', 'limit' => 3]);

        self::assertSame([['name' => 'Paris']], $cities['results']);
        self::assertSame('GET', $http->last()->getMethod());
        self::assertSame(
            'https://api.example.test/api/v2/geo/search?q=S%C3%A3o%20Paulo&limit=3',
            (string) $http->last()->getUri(),
        );
        self::assertSame('', (string) $http->last()->getBody());
    }

    public function testQueryCallAlongsideABody(): void
    {
        $http = new QueueClient(QueueClient::json([]));
        Factory::client($http)->natal->calculate(
            ['year' => 1990, 'month' => 6, 'day' => 15, 'hour' => 14, 'minute' => 30],
            ['include_minor' => true, 'unknown_is_skipped' => null],
        );

        self::assertSame('include_minor=true', $http->last()->getUri()->getQuery());
        self::assertSame(1990, $http->lastJsonBody()['year']);
    }

    public function testPathParametersAreEncoded(): void
    {
        $http = new QueueClient(QueueClient::json(['date' => '2026-02-17']));
        Factory::client($http)->chinese->calendar('2026/02 17', ['lang' => 'en']);

        self::assertSame(
            'https://api.example.test/api/v1/chinese/calendar/2026%2F02%2017?lang=en',
            (string) $http->last()->getUri(),
        );
    }

    public function testSvgResponseIsReturnedAsString(): void
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg"><circle r="1"/></svg>';
        $http = new QueueClient(new Response(200, ['Content-Type' => 'image/svg+xml'], $svg));
        $birth = ['year' => 1990, 'month' => 6, 'day' => 15, 'hour' => 14, 'minute' => 30];
        $result = Factory::client($http)->vedic->kpRender($birth);

        self::assertSame($svg, $result);
        self::assertSame('image/svg+xml, image/png', $http->last()->getHeaderLine('Accept'));
    }

    public function testPngResponseIsReturnedAsRawBytes(): void
    {
        $png = "\x89PNG\r\n\x1a\n\x00\x00\x00\rIHDR";
        $http = new QueueClient(new Response(200, ['Content-Type' => 'image/png'], $png));
        $result = Factory::client($http)->vedic->visual->chart([
            'year' => 1990,
            'month' => 6,
            'day' => 15,
            'hour' => 14,
            'minute' => 30,
            'divisions' => [1, 9],
            'format' => 'png',
        ]);

        self::assertSame($png, $result);
    }

    public function testIdempotencyKeyHeader(): void
    {
        $http = new QueueClient(QueueClient::json(['reply' => 'hi']));
        Factory::client($http)->western->chat(
            ['message' => 'hello'],
            new RequestOptions(idempotencyKey: 'chat-1'),
        );

        self::assertSame('chat-1', $http->last()->getHeaderLine('Idempotency-Key'));
    }

    public function testEmptyBodyIsSentAsJsonObject(): void
    {
        $http = new QueueClient(QueueClient::json([]));
        Factory::client($http)->request('POST', '/api/v1/x', body: []);

        self::assertSame('{}', (string) $http->last()->getBody());
    }

    public function testListQueryValuesRepeatTheKey(): void
    {
        $http = new QueueClient(QueueClient::json([]));
        Factory::client($http)->request('GET', '/api/v1/x', ['planets' => ['sun', 'moon'], 'flag' => false]);

        self::assertSame('planets=sun&planets=moon&flag=false', $http->last()->getUri()->getQuery());
    }

    public function testNestedQueryValuesAreRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Factory::client(new QueueClient())->request('GET', '/api/v1/x', ['a' => ['b' => 'c']]);
    }

    public function testInvalidJsonResponse(): void
    {
        $http = new QueueClient(new Response(200, ['Content-Type' => 'application/json'], '{not json'));
        $this->expectException(UnexpectedResponseException::class);
        Factory::client($http)->geo->search(['q' => 'Paris']);
    }
}
