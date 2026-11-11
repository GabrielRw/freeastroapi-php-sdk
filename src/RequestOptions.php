<?php

declare(strict_types=1);

namespace FreeAstroApi\Sdk;

use FreeAstroApi\Sdk\Exception\InvalidArgumentException;

/**
 * Per-request settings, passed as the last argument of every resource method.
 *
 * ```php
 * $client->vedic->panchang($birth, options: new RequestOptions(idempotencyKey: 'panchang-2026-01-14'));
 * ```
 */
final class RequestOptions
{
    /**
     * @param array<string, string> $headers extra headers; they cannot replace `x-api-key`
     * @param string|null $idempotencyKey sent as `Idempotency-Key`; also makes a POST eligible for retries
     * @param bool|null $retry true retries this request even if it is a POST without an idempotency key,
     *                         false disables retries, null keeps the default (GET/HEAD/OPTIONS or idempotency key)
     * @param int|null $maxRetries overrides the client's `maxRetries` for this request
     */
    public function __construct(
        public readonly array $headers = [],
        public readonly ?string $idempotencyKey = null,
        public readonly ?bool $retry = null,
        public readonly ?int $maxRetries = null,
    ) {
        if ($maxRetries !== null && $maxRetries < 0) {
            throw new InvalidArgumentException('maxRetries must be >= 0');
        }
    }
}
