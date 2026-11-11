<?php

declare(strict_types=1);

namespace FreeAstroApi\Sdk\Exception;

use FreeAstroApi\Sdk\Internal\Transport;

/**
 * 429 Too Many Requests, after any automatic retries.
 */
class RateLimitException extends ApiException
{
    /**
     * Seconds to wait before retrying: the `Retry-After` header, else `retry_after_ms` from the error
     * body; null when the API gave neither.
     */
    public function getRetryAfter(): ?float
    {
        return Transport::retryAfter($this->getResponse());
    }
}
