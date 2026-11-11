<?php

declare(strict_types=1);

namespace FreeAstroApi\Sdk\Exception;

use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Throwable;

/**
 * FreeAstroAPI answered with an error status. Subclasses cover the common statuses; this class is
 * thrown as-is for any other one. `getCode()` returns the HTTP status too.
 */
class ApiException extends RuntimeException implements FreeAstroException
{
    final public function __construct(
        string $message,
        private readonly ResponseInterface $response,
        private readonly ?RequestInterface $request = null,
        private readonly string $body = '',
        private readonly mixed $details = null,
        private readonly ?string $errorCode = null,
        private readonly ?string $requestId = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $response->getStatusCode(), $previous);
    }

    public function getStatusCode(): int
    {
        return $this->response->getStatusCode();
    }

    /** Raw response body. */
    public function getBody(): string
    {
        return $this->body;
    }

    /** Decoded JSON error body (for example `ErrorResponse` or FastAPI's `HTTPValidationError`), or null. */
    public function getDetails(): mixed
    {
        return $this->details;
    }

    /** Machine-readable error code from the body (`code` or `error.code`), when present. */
    public function getErrorCode(): ?string
    {
        return $this->errorCode;
    }

    /** `X-Request-Id` response header (or `request_id` / `trace_id` from the body); quote it to support. */
    public function getRequestId(): ?string
    {
        return $this->requestId;
    }

    public function getResponse(): ResponseInterface
    {
        return $this->response;
    }

    public function getRequest(): ?RequestInterface
    {
        return $this->request;
    }
}
