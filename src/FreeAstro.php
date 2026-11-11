<?php

declare(strict_types=1);

namespace FreeAstroApi\Sdk;

use FreeAstroApi\Sdk\Exception\ConfigurationException;
use FreeAstroApi\Sdk\Exception\FreeAstroException;
use FreeAstroApi\Sdk\Exception\InvalidArgumentException;
use FreeAstroApi\Sdk\Internal\Transport;
use GuzzleHttp\Client as GuzzleClient;
use Http\Discovery\Exception as DiscoveryException;
use Http\Discovery\Psr17FactoryDiscovery;
use Http\Discovery\Psr18ClientDiscovery;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Symfony\Component\HttpClient\HttpClient as SymfonyHttpClient;
use Symfony\Component\HttpClient\Psr18Client as SymfonyPsr18Client;

/**
 * FreeAstroAPI client. Every public operation is a method on a resource property:
 *
 * ```php
 * $client = new FreeAstro(apiKey: getenv('FREEASTRO_API_KEY'));
 * $chart = $client->natal->calculate(['year' => 1990, 'month' => 6, 'day' => 15, 'hour' => 14,
 *     'minute' => 30, 'city' => 'Paris']);
 * $insights = $client->western->natal->insights([...]);
 * ```
 *
 * Bodies and query parameters are plain arrays keyed by the API's field names; JSON responses are
 * returned as decoded arrays. The shapes are documented as PHPStan types in {@see Schemas}.
 */
final class FreeAstro extends ClientResources
{
    public const VERSION = '0.1.0';
    public const DEFAULT_BASE_URL = 'https://api.freeastroapi.com';
    public const DEFAULT_TIMEOUT = 20.0;
    public const DEFAULT_MAX_RETRIES = RetryPolicy::DEFAULT_MAX_RETRIES;

    private readonly Transport $transport;

    /**
     * @param string|null $apiKey defaults to the FREEASTRO_API_KEY environment variable
     * @param string|null $baseUrl defaults to FREEASTRO_BASE_URL, then https://api.freeastroapi.com
     * @param float $timeout seconds; applied when the SDK creates the Guzzle or Symfony client itself.
     *                       Configure timeouts on your own client when you pass `$httpClient`.
     * @param int $maxRetries automatic retries per request; see {@see RetryPolicy} for what is retried
     * @param ClientInterface|null $httpClient any PSR-18 client; discovered when omitted
     * @param RequestFactoryInterface|null $requestFactory PSR-17 factory; discovered when omitted
     * @param StreamFactoryInterface|null $streamFactory PSR-17 factory; discovered when omitted
     * @param array<string, string> $headers extra headers for every request
     *
     * @throws ConfigurationException when no API key is available or no HTTP client can be found
     * @throws InvalidArgumentException when an option is out of range
     */
    public function __construct(
        ?string $apiKey = null,
        ?string $baseUrl = null,
        float $timeout = self::DEFAULT_TIMEOUT,
        int $maxRetries = self::DEFAULT_MAX_RETRIES,
        ?ClientInterface $httpClient = null,
        ?RequestFactoryInterface $requestFactory = null,
        ?StreamFactoryInterface $streamFactory = null,
        array $headers = [],
    ) {
        $apiKey ??= self::env('FREEASTRO_API_KEY');
        if ($apiKey === null || trim($apiKey) === '') {
            throw new ConfigurationException(
                'A FreeAstroAPI key is required: pass apiKey or set the FREEASTRO_API_KEY environment variable.',
            );
        }
        $baseUrl = rtrim($baseUrl ?? self::env('FREEASTRO_BASE_URL') ?? self::DEFAULT_BASE_URL, '/');
        if (!preg_match('#^https?://[^/\s]+#i', $baseUrl)) {
            throw new InvalidArgumentException("baseUrl must be an http(s) URL, got \"$baseUrl\"");
        }
        if (!($timeout > 0)) {
            throw new InvalidArgumentException('timeout must be greater than 0 seconds');
        }
        if ($maxRetries < 0) {
            throw new InvalidArgumentException('maxRetries must be >= 0');
        }

        try {
            $httpClient ??= self::defaultHttpClient($timeout);
            $requestFactory ??= Psr17FactoryDiscovery::findRequestFactory();
            $streamFactory ??= Psr17FactoryDiscovery::findStreamFactory();
        } catch (DiscoveryException $e) {
            throw new ConfigurationException(
                'No PSR-18 HTTP client or PSR-17 factory found. Run `composer require guzzlehttp/guzzle` '
                . '(or symfony/http-client with nyholm/psr7), or pass httpClient/requestFactory/streamFactory.',
                0,
                $e,
            );
        }

        $this->transport = new Transport(
            apiKey: $apiKey,
            baseUrl: $baseUrl,
            httpClient: $httpClient,
            requestFactory: $requestFactory,
            streamFactory: $streamFactory,
            maxRetries: $maxRetries,
            headers: $headers,
        );
        parent::__construct($this->transport);
    }

    /**
     * Calls any endpoint, for example one added to the API after this SDK version. JSON responses
     * are decoded; other content types are returned as a string.
     *
     * @param array<string, mixed> $query
     *
     * @throws FreeAstroException
     */
    public function request(
        string $method,
        string $path,
        array $query = [],
        mixed $body = null,
        ?RequestOptions $options = null,
    ): mixed {
        return $this->transport->call($method, $path, [], $query, $body, $options, 'application/json, */*;q=0.8');
    }

    /**
     * Like request(), but returns the PSR-7 response (headers, status, raw body stream).
     * Error statuses still throw.
     *
     * @param array<string, mixed> $query
     *
     * @throws FreeAstroException
     */
    public function requestRaw(
        string $method,
        string $path,
        array $query = [],
        mixed $body = null,
        ?RequestOptions $options = null,
        string $accept = '*/*',
    ): ResponseInterface {
        return $this->transport->send($method, $path, [], $query, $body, $options, $accept);
    }

    private static function env(string $name): ?string
    {
        $value = getenv($name);
        if (!is_string($value) || $value === '') {
            $value = $_ENV[$name] ?? $_SERVER[$name] ?? null;
        }

        return is_string($value) && $value !== '' ? $value : null;
    }

    private static function defaultHttpClient(float $timeout): ClientInterface
    {
        // Guzzle 6 does not implement PSR-18; fall through to discovery for it.
        // @phpstan-ignore function.alreadyNarrowedType
        if (class_exists(GuzzleClient::class) && is_subclass_of(GuzzleClient::class, ClientInterface::class)) {
            return new GuzzleClient(['timeout' => $timeout, 'connect_timeout' => min($timeout, 10.0)]);
        }
        if (class_exists(SymfonyPsr18Client::class) && class_exists(SymfonyHttpClient::class)) {
            $symfony = SymfonyHttpClient::create(['timeout' => $timeout, 'max_duration' => $timeout]);

            return new SymfonyPsr18Client($symfony);
        }

        return Psr18ClientDiscovery::find();
    }
}
