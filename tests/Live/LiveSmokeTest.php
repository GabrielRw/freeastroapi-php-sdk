<?php

declare(strict_types=1);

namespace FreeAstroApi\Sdk\Tests\Live;

use FreeAstroApi\Sdk\FreeAstro;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Daily smoke test against production (.github/workflows/live-smoke.yml): three cheap read-only
 * calls. Retries are off so a failure never spends extra quota.
 *
 *     FREEASTRO_TEST_API_KEY=... vendor/bin/phpunit --testsuite live
 */
#[Group('live')]
final class LiveSmokeTest extends TestCase
{
    private static function client(): FreeAstro
    {
        $key = getenv('FREEASTRO_TEST_API_KEY');
        if (!is_string($key) || $key === '') {
            self::markTestSkipped('set FREEASTRO_TEST_API_KEY to call the production API');
        }
        $baseUrl = getenv('FREEASTRO_BASE_URL');

        return new FreeAstro(
            apiKey: $key,
            baseUrl: is_string($baseUrl) && $baseUrl !== '' ? $baseUrl : FreeAstro::DEFAULT_BASE_URL,
            timeout: 60.0,
            maxRetries: 0,
        );
    }

    public function testGeoSearch(): void
    {
        $cities = self::client()->geo->search(['q' => 'Paris', 'limit' => 1]);
        self::assertNotEmpty($cities['results']);
        self::assertNotEmpty($cities['results'][0]['timezone']);
    }

    public function testNatalCalculate(): void
    {
        $chart = self::client()->natal->calculate([
            'year' => 1990,
            'month' => 6,
            'day' => 15,
            'hour' => 14,
            'minute' => 30,
            'city' => 'Paris',
        ]);
        self::assertNotEmpty($chart);
    }

    public function testVedicPanchang(): void
    {
        $panchang = self::client()->vedic->panchang([
            'year' => 2026,
            'month' => 1,
            'day' => 14,
            'hour' => 6,
            'minute' => 0,
            'city' => 'Delhi',
        ]);
        self::assertNotEmpty($panchang);
    }
}
