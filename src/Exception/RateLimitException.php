<?php

declare(strict_types=1);

namespace FreeAstroApi\Sdk\Exception;

use FreeAstroApi\Sdk\Internal\Transport;

/**
 * 429 Too Many Requests, after any automatic retries.
 */
class RateLimitException extends ApiException
{
    /** Seconds to wait before retrying, from the `Retry-After` header, or null when absent. */
    public function getRetryAfter(): ?float
    {
        $value = $this->getResponse()->getHeaderLine('Retry-After');

        return $value === '' ? null : Transport::parseRetryAfter($value);
    }
}
