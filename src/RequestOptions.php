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
     * @param string|null $idempotencyKey sent as `Idempotency-Key`; also lets a side-effecting operation
     *                                    ({@see RetryPolicy::SIDE_EFFECTING_OPERATIONS}) retry transient errors
     * @param bool|null $retry true also retries transient errors (408, 5xx, network) of side-effecting operations
     *                         without an idempotency key, false disables every retry (429 included),
     *                         null keeps the default {@see RetryPolicy}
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
