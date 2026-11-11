<?php

declare(strict_types=1);

namespace FreeAstroApi\Sdk\Internal;

use Closure;
use DateTimeImmutable;
use FreeAstroApi\Sdk\Exception\ApiException;
use FreeAstroApi\Sdk\Exception\AuthenticationException;
use FreeAstroApi\Sdk\Exception\ConflictException;
use FreeAstroApi\Sdk\Exception\InvalidArgumentException;
use FreeAstroApi\Sdk\Exception\NetworkException;
use FreeAstroApi\Sdk\Exception\NotFoundException;
use FreeAstroApi\Sdk\Exception\PermissionDeniedException;
use FreeAstroApi\Sdk\Exception\RateLimitException;
use FreeAstroApi\Sdk\Exception\ServerException;
use FreeAstroApi\Sdk\Exception\UnexpectedResponseException;
use FreeAstroApi\Sdk\Exception\ValidationException;
use FreeAstroApi\Sdk\FreeAstro;
use FreeAstroApi\Sdk\RequestOptions;
use JsonException;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;

/**
 * Builds requests, sends them through the PSR-18 client with retries, and maps error responses.
 *
 * @internal used by the generated resources; call FreeAstro::request() instead
 */
final class Transport
{
    /** Statuses retried for replay-safe requests. */
    public const RETRY_STATUSES = [408, 429, 500, 502, 503, 504];
    private const IDEMPOTENT_METHODS = ['GET', 'HEAD', 'OPTIONS'];
    private const JSON_FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        | JSON_PRESERVE_ZERO_FRACTION;

    /** @var Closure(float): void */
    private readonly Closure $sleep;

    /**
     * @param array<string, string> $headers default headers for every request
     * @param (Closure(float): void)|null $sleep waits between retries, in seconds (tests replace it)
     */
    public function __construct(
        private readonly string $apiKey,
        private readonly string $baseUrl,
        private readonly ClientInterface $httpClient,
        private readonly RequestFactoryInterface $requestFactory,
        private readonly StreamFactoryInterface $streamFactory,
        private readonly int $maxRetries = 2,
        private readonly array $headers = [],
        private readonly float $retryBaseDelay = 0.5,
        private readonly float $maxRetryDelay = 10.0,
        ?Closure $sleep = null,
    ) {
        $this->sleep = $sleep ?? static function (float $seconds): void {
            if ($seconds > 0) {
                usleep((int) round($seconds * 1_000_000));
            }
        };
    }

    /**
     * Sends a request and decodes the JSON response body (null for an empty body).
     *
     * @param array<string, string|int> $pathParams values for `{name}` placeholders in $path
     * @param array<string, mixed> $query
     */
    public function json(
        string $method,
        string $path,
        array $pathParams = [],
        array $query = [],
        mixed $body = null,
        ?RequestOptions $options = null,
        string $accept = 'application/json',
    ): mixed {
        [$response, $request] = $this->exchange($method, $path, $pathParams, $query, $body, $options, $accept);

        return self::decodeSuccess($response, $request);
    }

    /**
     * Sends a request and returns the response body as a string (SVG, Markdown, or PNG/PDF bytes).
     *
     * @param array<string, string|int> $pathParams
     * @param array<string, mixed> $query
     */
    public function text(
        string $method,
        string $path,
        array $pathParams = [],
        array $query = [],
        mixed $body = null,
        ?RequestOptions $options = null,
        string $accept = '*/*',
    ): string {
        return (string) $this->exchange($method, $path, $pathParams, $query, $body, $options, $accept)[0]->getBody();
    }

    /**
     * Decodes JSON responses (by Content-Type) and returns any other body as a string (null when empty).
     *
     * @param array<string, string|int> $pathParams
     * @param array<string, mixed> $query
     */
    public function call(
        string $method,
        string $path,
        array $pathParams = [],
        array $query = [],
        mixed $body = null,
        ?RequestOptions $options = null,
        string $accept = 'application/json',
    ): mixed {
        [$response, $request] = $this->exchange($method, $path, $pathParams, $query, $body, $options, $accept);
        if (self::isJson($response->getHeaderLine('Content-Type'))) {
            return self::decodeSuccess($response, $request);
        }
        $contents = (string) $response->getBody();

        return $contents === '' ? null : $contents;
    }

    /**
     * Sends a request and returns the successful PSR-7 response.
     *
     * @param array<string, string|int> $pathParams
     * @param array<string, mixed> $query
     */
    public function send(
        string $method,
        string $path,
        array $pathParams = [],
        array $query = [],
        mixed $body = null,
        ?RequestOptions $options = null,
        string $accept = 'application/json',
    ): ResponseInterface {
        return $this->exchange($method, $path, $pathParams, $query, $body, $options, $accept)[0];
    }

    /**
     * @param array<string, string|int> $pathParams
     * @param array<string, mixed> $query
     * @return array{0: ResponseInterface, 1: RequestInterface}
     */
    private function exchange(
        string $method,
        string $path,
        array $pathParams,
        array $query,
        mixed $body,
        ?RequestOptions $options,
        string $accept,
    ): array {
        $method = strtoupper($method);
        $options ??= new RequestOptions();
        $url = $this->baseUrl . self::expandPath($path, $pathParams) . self::queryString($query);
        $payload = $body === null ? null : self::encodeBody($body);
        $retries = $this->retriesFor($method, $options);
        $attempt = 0;

        while (true) {
            $request = $this->buildRequest($method, $url, $payload, $options, $accept);
            try {
                $response = $this->httpClient->sendRequest($request);
            } catch (ClientExceptionInterface $e) {
                if ($attempt < $retries) {
                    ($this->sleep)($this->backoff($attempt));
                    $attempt++;
                    continue;
                }

                throw new NetworkException('Unable to reach FreeAstroAPI: ' . $e->getMessage(), $request, $e);
            }

            $status = $response->getStatusCode();
            if ($status >= 200 && $status < 300) {
                return [$response, $request];
            }
            if ($attempt < $retries && in_array($status, self::RETRY_STATUSES, true)) {
                $header = $response->getHeaderLine('Retry-After');
                $retryAfter = $header === '' ? null : self::parseRetryAfter($header);
                $delay = $retryAfter ?? $this->backoff($attempt);
                // Never retry sooner than the server asked; give up instead if that is too long.
                if ($delay <= $this->maxRetryDelay) {
                    ($this->sleep)($delay);
                    $attempt++;
                    continue;
                }
            }

            throw self::errorFromResponse($response, $request);
        }
    }

    private function retriesFor(string $method, RequestOptions $options): int
    {
        $max = $options->maxRetries ?? $this->maxRetries;
        if ($options->retry === false) {
            return 0;
        }
        $replaySafe = in_array($method, self::IDEMPOTENT_METHODS, true) || $options->idempotencyKey !== null;

        return $options->retry === true || $replaySafe ? $max : 0;
    }

    private function backoff(int $attempt): float
    {
        return min($this->retryBaseDelay * (2 ** $attempt), $this->maxRetryDelay);
    }

    private function buildRequest(
        string $method,
        string $url,
        ?string $payload,
        RequestOptions $options,
        string $accept,
    ): RequestInterface {
        $headers = ['User-Agent' => 'freeastroapi-php/' . FreeAstro::VERSION, 'Accept' => $accept];
        foreach ([$this->headers, $options->headers] as $extra) {
            foreach ($extra as $name => $value) {
                foreach (array_keys($headers) as $existing) {
                    if (strcasecmp($existing, $name) === 0) {
                        unset($headers[$existing]);
                    }
                }
                $headers[$name] = $value;
            }
        }
        $request = $this->requestFactory->createRequest($method, $url);
        foreach ($headers as $name => $value) {
            if (strcasecmp($name, 'x-api-key') !== 0) {
                $request = $request->withHeader($name, $value);
            }
        }
        $request = $request->withHeader('x-api-key', $this->apiKey);
        if ($options->idempotencyKey !== null) {
            $request = $request->withHeader('Idempotency-Key', $options->idempotencyKey);
        }
        if ($payload !== null) {
            if (!$request->hasHeader('Content-Type')) {
                $request = $request->withHeader('Content-Type', 'application/json');
            }
            $request = $request->withBody($this->streamFactory->createStream($payload));
        }

        return $request;
    }

    /**
     * @param array<string, string|int> $params
     */
    public static function expandPath(string $path, array $params): string
    {
        $expanded = preg_replace_callback('/\{([^}]+)\}/', static function (array $m) use ($params, $path): string {
            if (!array_key_exists($m[1], $params)) {
                throw new InvalidArgumentException("Missing path parameter {$m[1]} for $path");
            }
            $value = (string) $params[$m[1]];
            if ($value === '') {
                throw new InvalidArgumentException("Path parameter {$m[1]} must not be empty");
            }

            return rawurlencode($value);
        }, $path);

        return '/' . ltrim((string) $expanded, '/');
    }

    /**
     * Encodes query parameters: null values are skipped, booleans become `true`/`false` and lists repeat the key.
     *
     * @param array<string, mixed> $query
     */
    public static function queryString(array $query): string
    {
        $pairs = [];
        foreach ($query as $name => $value) {
            foreach (is_array($value) ? $value : [$value] as $key => $item) {
                if (is_array($value) && !is_int($key)) {
                    throw new InvalidArgumentException("Query parameter $name must be a scalar or a list");
                }
                if ($item === null) {
                    continue;
                }
                if (is_bool($item)) {
                    $item = $item ? 'true' : 'false';
                } elseif ($item instanceof \BackedEnum) {
                    $item = (string) $item->value;
                } elseif (is_int($item) || is_float($item) || is_string($item) || $item instanceof \Stringable) {
                    $item = (string) $item;
                } else {
                    throw new InvalidArgumentException("Query parameter $name must be a scalar or a list");
                }
                $pairs[] = rawurlencode((string) $name) . '=' . rawurlencode($item);
            }
        }

        return $pairs === [] ? '' : '?' . implode('&', $pairs);
    }

    private static function encodeBody(mixed $body): string
    {
        if ($body === []) {
            return '{}';
        }
        try {
            return json_encode($body, self::JSON_FLAGS);
        } catch (JsonException $e) {
            $message = 'The request body cannot be encoded as JSON: ' . $e->getMessage();

            throw new InvalidArgumentException($message, 0, $e);
        }
    }

    public static function isJson(string $contentType): bool
    {
        $base = strtolower(trim(explode(';', $contentType)[0]));

        return $base === 'application/json' || str_ends_with($base, '+json');
    }

    /** Seconds from a `Retry-After` value (delta-seconds or HTTP date), or null when unparseable. */
    public static function parseRetryAfter(string $value): ?float
    {
        $value = trim($value);
        if (is_numeric($value)) {
            return max(0.0, (float) $value);
        }
        $date = DateTimeImmutable::createFromFormat('D, d M Y H:i:s \G\M\T', $value, new \DateTimeZone('UTC'));
        if ($date === false) {
            return null;
        }

        return max(0.0, (float) ($date->getTimestamp() - time()));
    }

    private static function decodeSuccess(ResponseInterface $response, RequestInterface $request): mixed
    {
        $body = (string) $response->getBody();
        if (trim($body) === '') {
            return null;
        }
        try {
            return json_decode($body, true, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (JsonException $e) {
            throw new UnexpectedResponseException(
                'FreeAstroAPI returned a response that is not valid JSON: ' . $e->getMessage(),
                $response,
                $request,
                $body,
                null,
                null,
                self::requestId($response, null),
                $e,
            );
        }
    }

    public static function errorFromResponse(
        ResponseInterface $response,
        ?RequestInterface $request = null,
    ): ApiException {
        $status = $response->getStatusCode();
        $body = (string) $response->getBody();
        $details = null;
        if ($body !== '') {
            try {
                $details = json_decode($body, true, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
            } catch (JsonException) {
                $details = null;
            }
        }
        $reason = $response->getReasonPhrase();
        $message = self::messageFrom($details) ?? ($reason !== '' ? $reason : 'Request failed');
        $message = sprintf('FreeAstroAPI returned HTTP %d: %s', $status, $message);
        $class = match (true) {
            $status === 401 => AuthenticationException::class,
            $status === 403 => PermissionDeniedException::class,
            $status === 404 => NotFoundException::class,
            $status === 409 => ConflictException::class,
            $status === 400, $status === 422 => ValidationException::class,
            $status === 429 => RateLimitException::class,
            $status >= 500 => ServerException::class,
            default => ApiException::class,
        };

        return new $class(
            $message,
            $response,
            $request,
            $body,
            $details,
            self::errorCode($details),
            self::requestId($response, $details),
        );
    }

    private static function messageFrom(mixed $details): ?string
    {
        if (!is_array($details)) {
            return is_string($details) && trim($details) !== '' ? trim($details) : null;
        }
        $detail = $details['detail'] ?? null;
        if (is_string($detail) && trim($detail) !== '') {
            $title = $details['title'] ?? null;

            return is_string($title) && $title !== '' && $title !== $detail ? "$title: $detail" : $detail;
        }
        if (is_array($detail) && $detail !== []) {
            $parts = [];
            foreach (array_slice($detail, 0, 3) as $item) {
                if (is_array($item) && is_string($item['msg'] ?? null)) {
                    $loc = is_array($item['loc'] ?? null)
                        ? implode('.', array_filter($item['loc'], static fn ($p) => is_string($p) || is_int($p)))
                        : '';
                    $parts[] = ($loc !== '' ? "$loc: " : '') . $item['msg'];
                }
            }
            if ($parts !== []) {
                return implode('; ', $parts) . (count($detail) > 3 ? sprintf(' (+%d more)', count($detail) - 3) : '');
            }
        }
        foreach (['message', 'error', 'title'] as $key) {
            $value = $details[$key] ?? null;
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
            if (is_array($value) && is_string($value['message'] ?? null) && trim($value['message']) !== '') {
                return trim($value['message']);
            }
        }

        return null;
    }

    private static function errorCode(mixed $details): ?string
    {
        if (!is_array($details)) {
            return null;
        }
        $code = $details['code'] ?? (is_array($details['error'] ?? null) ? ($details['error']['code'] ?? null) : null);

        return is_string($code) || is_int($code) ? (string) $code : null;
    }

    private static function requestId(ResponseInterface $response, mixed $details): ?string
    {
        $header = $response->getHeaderLine('X-Request-Id');
        if ($header !== '') {
            return $header;
        }
        if (is_array($details)) {
            foreach (['request_id', 'trace_id'] as $key) {
                if (is_string($details[$key] ?? null) && $details[$key] !== '') {
                    return $details[$key];
                }
            }
        }

        return null;
    }
}
