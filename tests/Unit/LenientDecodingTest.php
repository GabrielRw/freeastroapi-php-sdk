<?php

declare(strict_types=1);

namespace FreeAstroApi\Sdk\Tests\Unit;

use FreeAstroApi\Sdk\Tests\Support\Factory;
use FreeAstroApi\Sdk\Tests\Support\QueueClient;
use PHPUnit\Framework\TestCase;

/**
 * Responses are decoded JSON arrays and are never validated: a response that drifts from the spec
 * (required fields missing, nulls, unknown fields or enum values) is returned as-is.
 */
final class LenientDecodingTest extends TestCase
{
    public function testResponsesThatDriftFromTheSpecDecodeWithoutErrors(): void
    {
        // MoonPhaseResponse requires `timestamp`, `phase` and `next_phases`; MoonPhaseData requires a
        // non-null `illumination` and `name` is an enum.
        $drifted = [
            'phase' => [
                'name' => 'Super Blue Moon',
                'phase_angle_deg' => 179.5,
                'illumination' => null,
                'age_days' => 14.7,
                'distance_km' => 384400.25,
                'is_waxing' => false,
                'brand_new_field' => ['nested' => true],
            ],
            'next_phases' => ['new_moon' => '2026-11-20T06:47:00Z'],
            'unknown_top_level' => 'kept',
        ];
        $http = new QueueClient(QueueClient::json($drifted));

        $result = Factory::client($http)->moon->phase();

        self::assertSame($drifted, $result);
        self::assertArrayNotHasKey('timestamp', $result);
    }

    public function testRequiredFieldsMissingFromAnErrorBodyAreTolerated(): void
    {
        $http = new QueueClient(QueueClient::json(['unexpected' => ['shape' => 1]], 503));

        try {
            Factory::client($http, 0)->moon->phase();
            self::fail('Expected a ServerException');
        } catch (\FreeAstroApi\Sdk\Exception\ServerException $e) {
            self::assertSame(['unexpected' => ['shape' => 1]], $e->getDetails());
            self::assertNull($e->getErrorCode());
        }
    }
}
