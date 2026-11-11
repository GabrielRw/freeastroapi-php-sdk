<?php

declare(strict_types=1);

namespace FreeAstroApi\Sdk\Tests\Support;

use GuzzleHttp\Psr7\Response;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

/**
 * PSR-18 client that replays queued responses (or throws queued exceptions) and records requests.
 */
final class QueueClient implements ClientInterface
{
    /** @var list<RequestInterface> */
    public array $requests = [];

    /** @var list<ResponseInterface|ClientExceptionInterface> */
    private array $queue;

    public function __construct(ResponseInterface|ClientExceptionInterface ...$queue)
    {
        $this->queue = array_values($queue);
    }

    /**
     * @param array<string, string> $headers
     */
    public static function json(mixed $data, int $status = 200, array $headers = []): Response
    {
        return new Response(
            $status,
            $headers + ['Content-Type' => 'application/json'],
            json_encode($data, JSON_THROW_ON_ERROR),
        );
    }

    public function push(ResponseInterface|ClientExceptionInterface $next): void
    {
        $this->queue[] = $next;
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $this->requests[] = $request;
        $next = array_shift($this->queue) ?? throw new RuntimeException('No queued response for ' . $request->getUri());
        if ($next instanceof ClientExceptionInterface) {
            throw $next;
        }

        return $next;
    }

    public function last(): RequestInterface
    {
        return $this->requests[count($this->requests) - 1] ?? throw new RuntimeException('No request was sent');
    }

    /**
     * @return array<mixed>
     */
    public function lastJsonBody(): array
    {
        $decoded = json_decode((string) $this->last()->getBody(), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) {
            throw new RuntimeException('Request body is not a JSON object');
        }

        return $decoded;
    }
}
