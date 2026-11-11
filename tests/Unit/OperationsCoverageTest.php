<?php

declare(strict_types=1);

namespace FreeAstroApi\Sdk\Tests\Unit;

use FreeAstroApi\Sdk\Operations;
use FreeAstroApi\Sdk\Tests\Support\Accessor;
use FreeAstroApi\Sdk\Tests\Support\Factory;
use FreeAstroApi\Sdk\Tests\Support\QueueClient;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionNamedType;

/**
 * Every operationId in spec/freeastro.json has a client method that sends the right request.
 */
final class OperationsCoverageTest extends TestCase
{
    /**
     * @return array<string, string> operationId => "METHOD path"
     */
    private static function specOperations(): array
    {
        $spec = json_decode(
            (string) file_get_contents(dirname(__DIR__, 2) . '/spec/freeastro.json'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        self::assertIsArray($spec);
        self::assertIsArray($spec['paths']);
        $operations = [];
        foreach ($spec['paths'] as $path => $item) {
            self::assertIsArray($item);
            foreach (['get', 'post', 'put', 'patch', 'delete'] as $method) {
                $op = $item[$method] ?? null;
                if (is_array($op) && is_string($op['operationId'] ?? null)) {
                    $operations[$op['operationId']] = strtoupper($method) . ' ' . $path;
                }
            }
        }
        ksort($operations);

        return $operations;
    }

    public function testEveryOperationIdIsGenerated(): void
    {
        $spec = self::specOperations();
        $generated = array_map(static fn (array $o): string => $o['method'] . ' ' . $o['path'], Operations::ALL);
        ksort($generated);

        self::assertCount(142, $spec, 'the vendored spec has 142 operations; update this when the API grows');
        self::assertSame($spec, $generated);
        self::assertSame(count($spec), Operations::COUNT);
    }

    public function testAccessorsAreUnique(): void
    {
        $accessors = array_map(
            static fn (array $o): string => strtolower(implode('.', $o['accessor'])),
            Operations::ALL,
        );
        self::assertSame(count($accessors), count(array_unique($accessors)));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function operationIds(): iterable
    {
        foreach (array_keys(Operations::ALL) as $id) {
            yield $id => [$id];
        }
    }

    #[DataProvider('operationIds')]
    public function testOperationMethodSendsTheDocumentedRequest(string $id): void
    {
        $info = Operations::ALL[$id];
        $http = new QueueClient(self::responseFor($info['responseTypes']));
        $client = Factory::client($http, 0);

        $accessor = $info['accessor'];
        $method = array_pop($accessor);
        $target = Accessor::resolve($client, $accessor);
        self::assertTrue(method_exists($target, $method), "missing method $method for $id");
        self::assertNotSame($client, $target);

        $reflection = new ReflectionMethod($target, $method);
        $args = [];
        $expectedPath = $info['path'];
        foreach ($reflection->getParameters() as $parameter) {
            $name = $parameter->getName();
            if ($name === 'options') {
                continue;
            }
            if ($name === 'body') {
                $args[] = [];
                continue;
            }
            if ($name === 'query') {
                $args[] = array_fill_keys($info['requiredQuery'], 'x');
                continue;
            }
            $type = $parameter->getType();
            $value = $type instanceof ReflectionNamedType && $type->getName() === 'int' ? 7 : 'p-' . $name;
            $args[] = $value;
        }
        foreach ($info['pathParams'] as $i => $param) {
            $value = $args[$i];
            self::assertTrue(is_string($value) || is_int($value));
            $expectedPath = str_replace('{' . $param . '}', rawurlencode((string) $value), $expectedPath);
        }

        $reflection->invokeArgs($target, $args);

        $request = $http->last();
        self::assertSame($info['method'], $request->getMethod());
        self::assertSame($expectedPath, $request->getUri()->getPath());
        self::assertSame($info['hasBody'], (string) $request->getBody() !== '');
        parse_str($request->getUri()->getQuery(), $query);
        self::assertSame($info['requiredQuery'], array_keys($query));
    }

    /**
     * @param list<string> $types
     */
    private static function responseFor(array $types): Response
    {
        $type = $types[0] ?? 'application/json';
        if (str_contains($type, 'json')) {
            return QueueClient::json(new \stdClass());
        }

        return new Response(200, ['Content-Type' => $type], 'body');
    }
}
