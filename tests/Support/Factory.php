<?php

declare(strict_types=1);

namespace FreeAstroApi\Sdk\Tests\Support;

use Closure;
use FreeAstroApi\Sdk\FreeAstro;
use FreeAstroApi\Sdk\Internal\Transport;
use GuzzleHttp\Psr7\HttpFactory;

final class Factory
{
    public static function client(QueueClient $http, int $maxRetries = 2): FreeAstro
    {
        $factory = new HttpFactory();

        return new FreeAstro(
            apiKey: 'test-key',
            baseUrl: 'https://api.example.test/',
            maxRetries: $maxRetries,
            httpClient: $http,
            requestFactory: $factory,
            streamFactory: $factory,
        );
    }

    /**
     * @param list<float> $sleeps receives every delay the transport waits for
     * @param float $jitter what the jitter source returns (1.0: every backoff waits its full ceiling)
     */
    public static function transport(
        QueueClient $http,
        array &$sleeps,
        int $maxRetries = 2,
        float $jitter = 1.0,
    ): Transport {
        $factory = new HttpFactory();
        $sleep = Closure::fromCallable(static function (float $seconds) use (&$sleeps): void {
            $sleeps[] = $seconds;
        });

        return new Transport(
            apiKey: 'test-key',
            baseUrl: 'https://api.example.test',
            httpClient: $http,
            requestFactory: $factory,
            streamFactory: $factory,
            maxRetries: $maxRetries,
            sleep: $sleep,
            random: static fn (): float => $jitter,
        );
    }
}
