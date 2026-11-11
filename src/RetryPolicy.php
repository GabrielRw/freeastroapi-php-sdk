<?php

declare(strict_types=1);

namespace FreeAstroApi\Sdk;

/**
 * The SDK's automatic retry policy, shared by every FreeAstroAPI SDK.
 *
 * - 429 is retried for every operation: the request was rejected before it ran.
 * - 408, 500, 502, 503, 504, network errors and timeouts are retried for every operation except
 *   {@see self::SIDE_EFFECTING_OPERATIONS}, which are retried only with an idempotency key
 *   (`Idempotency-Key` header) or `new RequestOptions(retry: true)`.
 * - Other 4xx statuses are never retried.
 *
 * Waits use exponential backoff with full jitter (a random delay up to 0.5 s, 1 s, 2 s, ... capped
 * at 8 s). A `Retry-After` header or a `retry_after_ms` error field replaces the backoff; when it
 * asks for more than 30 s the SDK throws instead of waiting.
 */
final class RetryPolicy
{
    public const DEFAULT_MAX_RETRIES = 2;
    public const INITIAL_DELAY = 0.5;
    public const BACKOFF_FACTOR = 2.0;
    public const MAX_DELAY = 8.0;
    /** Longest server-requested wait (seconds) the SDK sleeps for; anything longer throws at once. */
    public const MAX_RETRY_AFTER = 30.0;

    /** Retried for every operation. */
    public const RATE_LIMIT_STATUS = 429;
    /** Retried unless the operation is side-effecting and not made replay-safe. */
    public const TRANSIENT_STATUSES = [408, 500, 502, 503, 504];

    /**
     * Operations that may create a job, spend credits or run an LLM, so a transient failure is
     * retried only when the caller supplied an idempotency key or opted in with `retry: true`.
     */
    public const SIDE_EFFECTING_OPERATIONS = [
        'v1_ai_generate',
        'v1_natal_calculate',
        'v1_western_transits_insights',
        'v1_western_transits_timeline',
        'v2_vedic_chat',
        'v2_vedic_qa',
        'v2_western_chat',
    ];

    private function __construct()
    {
    }

    /**
     * Whether a request is side-effecting: by operationId, or for generic `request()` calls by
     * matching the method and path against the side-effecting operations.
     */
    public static function isSideEffecting(?string $operationId, string $method, string $path): bool
    {
        if ($operationId !== null) {
            return in_array($operationId, self::SIDE_EFFECTING_OPERATIONS, true);
        }
        $path = '/' . trim(explode('?', $path, 2)[0], '/');
        foreach (self::SIDE_EFFECTING_OPERATIONS as $id) {
            $operation = Operations::ALL[$id];
            if (strcasecmp($operation['method'], $method) === 0 && $operation['path'] === $path) {
                return true;
            }
        }

        return false;
    }
}
