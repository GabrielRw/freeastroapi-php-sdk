<?php

declare(strict_types=1);

namespace FreeAstroApi\Sdk\Exception;

use Psr\Http\Message\RequestInterface;
use RuntimeException;
use Throwable;

/**
 * The request did not get an HTTP response (DNS, connection, TLS or timeout failure), after any retries.
 * The PSR-18 client's exception is available as `getPrevious()`.
 */
final class NetworkException extends RuntimeException implements FreeAstroException
{
    public function __construct(
        string $message,
        private readonly RequestInterface $request,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public function getRequest(): RequestInterface
    {
        return $this->request;
    }
}
