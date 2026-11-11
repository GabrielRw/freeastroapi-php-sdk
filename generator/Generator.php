<?php

declare(strict_types=1);

namespace FreeAstroApi\Sdk\Generator;

use RuntimeException;

/**
 * Turns the vendored OpenAPI document into resource classes, PHPStan array-shape type aliases
 * and an operation table. Pure function of the spec: no I/O, deterministic output.
 *
 * Naming follows the TypeScript and Python SDKs: the first path segment after `/api/vN/` is the
 * resource, the second becomes a sub-resource when it is not itself an operation, and when an
 * operation exists in several API versions the latest keeps the plain name while older ones get
 * a `V1`/`V2` suffix.
 */
final class Generator
{
    public const RUNTIME_NAMESPACE = 'FreeAstroApi\\Sdk';

    private const HTTP_METHODS = ['get', 'post', 'put', 'patch', 'delete'];
    /** Method names for operations whose path has nothing after the resource. */
    private const EMPTY_NAME = ['v1_sky_events' => 'list'];
    /** anyOf/oneOf members made only of these keys add validation, not shape. */
    private const CONSTRAINT_KEYS = ['required', 'not', 'title', 'description', 'minProperties', 'maxProperties'];
    /** PHPDoc type keywords that a type alias must not shadow. */
    private const RESERVED_TYPES = [
        'array', 'bool', 'boolean', 'callable', 'class-string', 'double', 'false', 'float', 'int', 'integer',
        'iterable', 'list', 'mixed', 'never', 'null', 'numeric', 'object', 'parent', 'resource', 'scalar',
        'self', 'static', 'string', 'true', 'void', 'non-empty-array', 'non-empty-list', 'non-empty-string',
        'positive-int', 'negative-int', 'array-key', 'key-of', 'value-of', 'int-mask', 'never-return',
    ];
    /** Class names imported by generated resource files. */
    private const IMPORTED_CLASSES = ['FreeAstroException', 'RequestOptions', 'Schemas', 'Transport'];
    private const MAX_LINE = 120;
    private const WRAP = 100;

    /** @var array<string, mixed> */
    private array $spec;
    private string $namespace;
    /** @var array<string, array<string, mixed>> */
    private array $schemas;
    /** @var array<string, string> schema name => alias name */
    private array $aliases = [];
    /** @var array<string, int> schema name => strongly connected component id */
    private array $component = [];
    /** @var list<array<string, mixed>> */
    private array $operations = [];
    /** Alias names used while rendering the current class. @var array<string, true> */
    private array $used = [];

    /**
     * @param array<string, mixed> $spec
     */
    public function __construct(array $spec, string $namespace = self::RUNTIME_NAMESPACE)
    {
        $this->spec = $spec;
        $this->namespace = trim($namespace, '\\');
        $schemas = $spec['components']['schemas'] ?? [];
        $this->schemas = is_array($schemas) ? $schemas : [];
        ksort($this->schemas);
        $this->assignAliases();
        $this->findCycles();
        $this->collectOperations();
        $this->assignNames();
    }

    public function operationCount(): int
    {
        return count($this->operations);
    }

    public function schemaCount(): int
    {
        return count($this->schemas);
    }

    /**
     * @return array<string, string> file path relative to src/ => contents
     */
    public function files(): array
    {
        $files = ['Schemas.php' => $this->renderSchemas()];
        $tree = $this->resourceTree();
        foreach ($tree as $resource => $node) {
            foreach ($node['subs'] as $sub => $ops) {
                $class = self::pascal($sub) . 'Resource';
                $files['Resources/' . self::pascal($resource) . '/' . $class . '.php'] = $this->renderResource(
                    $this->namespace . '\\Resources\\' . self::pascal($resource),
                    $class,
                    '$client->' . self::camel($resource) . '->' . self::camel($sub),
                    [],
                    $ops,
                );
            }
            $subs = [];
            foreach (array_keys($node['subs']) as $sub) {
                $subs[self::camel($sub)] = self::pascal($resource) . '\\' . self::pascal($sub) . 'Resource';
            }
            $files['Resources/' . self::pascal($resource) . 'Resource.php'] = $this->renderResource(
                $this->namespace . '\\Resources',
                self::pascal($resource) . 'Resource',
                '$client->' . self::camel($resource),
                $subs,
                $node['methods'],
            );
        }
        $files['ClientResources.php'] = $this->renderClientResources(array_keys($tree));
        $files['Operations.php'] = $this->renderOperations();
        ksort($files);

        return $files;
    }

    // ------------------------------------------------------------------ naming helpers

    /** @return list<string> */
    private static function words(string $text): array
    {
        $text = (string) preg_replace('/([a-z0-9])([A-Z])/', '$1_$2', $text);
        $parts = preg_split('/[^A-Za-z0-9]+/', $text) ?: [];

        return array_values(array_filter(array_map('strtolower', $parts), static fn ($p) => $p !== ''));
    }

    public static function snake(string $text): string
    {
        return implode('_', self::words($text));
    }

    public static function camel(string $text): string
    {
        $out = '';
        foreach (self::words($text) as $i => $word) {
            $out .= $i === 0 ? $word : ucfirst($word);
        }

        return $out;
    }

    public static function pascal(string $text): string
    {
        return ucfirst(self::camel($text));
    }

    private static function isParam(string $segment): bool
    {
        return str_starts_with($segment, '{') && str_ends_with($segment, '}');
    }

    private static function export(mixed $value): string
    {
        if (is_string($value)) {
            return "'" . str_replace(['\\', "'"], ['\\\\', "\\'"], $value) . "'";
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if ($value === null) {
            return 'null';
        }
        if (is_int($value)) {
            return (string) $value;
        }
        if (is_array($value)) {
            if ($value === []) {
                return '[]';
            }
            $items = [];
            $isList = array_is_list($value);
            foreach ($value as $k => $v) {
                $items[] = ($isList ? '' : self::export($k) . ' => ') . self::export($v);
            }

            return '[' . implode(', ', $items) . ']';
        }
        throw new RuntimeException('cannot export ' . get_debug_type($value));
    }

    // ------------------------------------------------------------------ schemas -> PHPStan types

    private function assignAliases(): void
    {
        $taken = [];
        foreach (array_keys($this->schemas) as $name) {
            $alias = preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name) ? $name : self::pascal($name);
            if ($alias === '' || ctype_digit($alias[0])) {
                $alias = 'Schema' . $alias;
            }
            $lower = strtolower($alias);
            if (in_array($lower, self::RESERVED_TYPES, true) || in_array($alias, self::IMPORTED_CLASSES, true)) {
                $alias .= 'Schema';
            }
            while (isset($taken[strtolower($alias)])) {
                $alias .= '_';
            }
            $taken[strtolower($alias)] = true;
            $this->aliases[$name] = $alias;
        }
    }

    /** @param mixed $schema */
    private static function refName($schema): ?string
    {
        if (is_array($schema) && isset($schema['$ref']) && is_string($schema['$ref'])) {
            $ref = $schema['$ref'];
            if (str_starts_with($ref, '#/components/schemas/')) {
                return str_replace(['~1', '~0'], ['/', '~'], substr($ref, strlen('#/components/schemas/')));
            }
        }

        return null;
    }

    /**
     * Component schemas referenced by a schema, without following the references.
     *
     * @param mixed $schema
     * @param array<string, true> $out
     * @return array<string, true>
     */
    private static function refsIn($schema, array $out = []): array
    {
        if (!is_array($schema)) {
            return $out;
        }
        $name = self::refName($schema);
        if ($name !== null) {
            $out[$name] = true;

            return $out;
        }
        foreach ($schema as $value) {
            $out = self::refsIn($value, $out);
        }

        return $out;
    }

    /** Tarjan's algorithm: PHPStan rejects circular type aliases, so in-cycle references are widened. */
    private function findCycles(): void
    {
        $graph = [];
        foreach ($this->schemas as $name => $schema) {
            $graph[$name] = array_values(array_filter(
                array_keys(self::refsIn($schema)),
                fn ($ref) => isset($this->schemas[$ref]),
            ));
        }
        $index = 0;
        $indices = [];
        $low = [];
        $stack = [];
        $onStack = [];
        $componentId = 0;
        $strongConnect = function (string $v) use (
            &$strongConnect,
            &$index,
            &$indices,
            &$low,
            &$stack,
            &$onStack,
            &$componentId,
            $graph,
        ): void {
            $indices[$v] = $low[$v] = $index++;
            $stack[] = $v;
            $onStack[$v] = true;
            foreach ($graph[$v] as $w) {
                if (!isset($indices[$w])) {
                    $strongConnect($w);
                    $low[$v] = min($low[$v], $low[$w]);
                } elseif (isset($onStack[$w])) {
                    $low[$v] = min($low[$v], $indices[$w]);
                }
            }
            if ($low[$v] === $indices[$v]) {
                $members = [];
                do {
                    $w = array_pop($stack);
                    unset($onStack[$w]);
                    $members[] = $w;
                } while ($w !== $v);
                $selfLoop = in_array($v, $graph[$v], true);
                if (count($members) > 1 || $selfLoop) {
                    foreach ($members as $m) {
                        $this->component[$m] = $componentId;
                    }
                }
                $componentId++;
            }
        };
        foreach (array_keys($graph) as $name) {
            if (!isset($indices[$name])) {
                $strongConnect((string) $name);
            }
        }
    }

    /**
     * Follows a local `$ref` (parameters, request bodies, responses) to its target.
     *
     * @param mixed $node
     * @return array<string, mixed>
     */
    private function resolve($node, int $depth = 0): array
    {
        if (!is_array($node)) {
            return [];
        }
        $ref = $node['$ref'] ?? null;
        if (!is_string($ref) || self::refName($node) !== null) {
            return self::refName($node) !== null ? $this->deref($node) : $node;
        }
        if ($depth > 10 || !str_starts_with($ref, '#/')) {
            return [];
        }
        $target = $this->spec;
        foreach (explode('/', substr($ref, 2)) as $part) {
            $part = str_replace(['~1', '~0'], ['/', '~'], $part);
            if (!is_array($target) || !array_key_exists($part, $target)) {
                return [];
            }
            $target = $target[$part];
        }

        return $this->resolve($target, $depth + 1);
    }

    /**
     * @param mixed $schema
     * @param list<string> $stack refs being expanded (allOf merging)
     * @return array<string, mixed>
     */
    private function deref($schema, array $stack = []): array
    {
        while (is_array($schema) && ($name = self::refName($schema)) !== null) {
            if (in_array($name, $stack, true) || !isset($this->schemas[$name])) {
                return [];
            }
            $stack[] = $name;
            $schema = $this->schemas[$name];
        }

        return is_array($schema) ? $schema : [];
    }

    /**
     * @param array<string, mixed> $schema
     * @return list<mixed>|null
     */
    private static function shapeUnion(array $schema): ?array
    {
        $union = $schema['anyOf'] ?? $schema['oneOf'] ?? null;
        if (!is_array($union) || $union === []) {
            return null;
        }
        foreach ($union as $member) {
            if (!is_array($member) || array_diff(array_keys($member), self::CONSTRAINT_KEYS) !== []) {
                return array_values($union);
            }
        }

        return null;
    }

    /** @param mixed $schema */
    private function isArrayLike($schema, int $depth = 0): bool
    {
        if ($depth > 20 || !is_array($schema)) {
            return false;
        }
        if (self::refName($schema) !== null) {
            return $this->isArrayLike($this->deref($schema), $depth + 1);
        }
        $union = self::shapeUnion($schema);
        if ($union !== null) {
            foreach ($union as $member) {
                if (!$this->isArrayLike($member, $depth + 1)) {
                    return false;
                }
            }

            return true;
        }
        if (isset($schema['allOf']) && is_array($schema['allOf']) && $schema['allOf'] !== []) {
            foreach ($schema['allOf'] as $member) {
                if (!$this->isArrayLike($member, $depth + 1)) {
                    return false;
                }
            }

            return true;
        }
        $type = $schema['type'] ?? null;
        if (is_array($type)) {
            return array_diff($type, ['object', 'array']) === [];
        }

        return $type === 'object' || $type === 'array'
            || (!isset($schema['type']) && (isset($schema['properties']) || isset($schema['additionalProperties'])));
    }

    private static function literal(mixed $value): ?string
    {
        if (is_string($value)) {
            return "'" . str_replace(['\\', "'"], ['\\\\', "\\'"], $value) . "'";
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if ($value === null) {
            return 'null';
        }
        if (is_int($value)) {
            return (string) $value;
        }
        if (is_float($value)) {
            return 'float';
        }

        return null;
    }

    /** @param list<string> $members */
    private static function union(array $members): string
    {
        $unique = [];
        foreach ($members as $member) {
            foreach (self::splitUnion($member) as $part) {
                $unique[$part] = true;
            }
        }
        if (isset($unique['mixed'])) {
            return 'mixed';
        }
        $keys = array_keys($unique);
        // `null` last reads naturally (`string|null`).
        usort($keys, static fn ($a, $b) => ($a === 'null') <=> ($b === 'null'));

        return implode('|', $keys);
    }

    /** @return list<string> top-level members of a rendered union */
    private static function splitUnion(string $type): array
    {
        $parts = [];
        $depth = 0;
        $current = '';
        $quote = null;
        $length = strlen($type);
        for ($i = 0; $i < $length; $i++) {
            $ch = $type[$i];
            if ($quote !== null) {
                $current .= $ch;
                if ($ch === '\\' && $i + 1 < $length) {
                    $current .= $type[++$i];
                } elseif ($ch === $quote) {
                    $quote = null;
                }
                continue;
            }
            if ($ch === "'" || $ch === '"') {
                $quote = $ch;
            } elseif ($ch === '{' || $ch === '<' || $ch === '(') {
                $depth++;
            } elseif ($ch === '}' || $ch === '>' || $ch === ')') {
                $depth--;
            } elseif ($ch === '|' && $depth === 0) {
                $parts[] = $current;
                $current = '';
                continue;
            }
            $current .= $ch;
        }
        $parts[] = $current;

        return $parts;
    }

    /**
     * Renders a schema as a PHPStan type. Multi-line shapes are indented for a docblock.
     *
     * @param mixed $schema
     * @param string|null $owner alias being defined (to widen references within its cycle)
     */
    private function type($schema, int $indent = 0, ?string $owner = null, int $depth = 0): string
    {
        if (!is_array($schema) || $schema === [] || $depth > 40) {
            return 'mixed';
        }
        $name = self::refName($schema);
        if ($name !== null) {
            if (!isset($this->schemas[$name])) {
                return 'mixed';
            }
            $sameCycle = $owner !== null && isset($this->component[$owner], $this->component[$name])
                && $this->component[$owner] === $this->component[$name];
            if ($sameCycle) {
                return $this->isArrayLike($schema) ? 'array<array-key, mixed>' : 'mixed';
            }
            $alias = $this->aliases[$name];
            $this->used[$alias] = true;

            return $alias;
        }
        if (array_key_exists('const', $schema)) {
            return self::literal($schema['const']) ?? 'mixed';
        }
        if (isset($schema['enum']) && is_array($schema['enum']) && $schema['enum'] !== []) {
            $values = [];
            foreach ($schema['enum'] as $value) {
                $literal = self::literal($value);
                if ($literal === null) {
                    return 'mixed';
                }
                $values[] = $literal;
            }

            return self::union($values);
        }
        $union = self::shapeUnion($schema);
        if ($union !== null) {
            return self::union(array_map(fn ($s) => $this->type($s, $indent, $owner, $depth + 1), $union));
        }
        if (isset($schema['allOf']) && is_array($schema['allOf']) && $schema['allOf'] !== []) {
            if (count($schema['allOf']) === 1 && !isset($schema['properties'])) {
                return $this->type($schema['allOf'][0], $indent, $owner, $depth + 1);
            }

            return $this->mergedAllOf($schema, $indent, $owner, $depth);
        }
        $type = $schema['type'] ?? null;
        if (is_array($type)) {
            $members = [];
            foreach ($type as $t) {
                $members[] = $this->type(['type' => $t] + $schema, $indent, $owner, $depth + 1);
            }

            return self::union($members);
        }
        switch ($type) {
            case 'string':
                return 'string';
            case 'integer':
                return 'int';
            case 'number':
                return 'float|int';
            case 'boolean':
                return 'bool';
            case 'null':
                return 'null';
            case 'array':
                return 'list<' . $this->type($schema['items'] ?? null, $indent, $owner, $depth + 1) . '>';
        }
        if ($type === 'object' || isset($schema['properties']) || isset($schema['additionalProperties'])) {
            return $this->objectType($schema, $indent, $owner, $depth);
        }

        return 'mixed';
    }

    /**
     * @param array<string, mixed> $schema
     */
    private function objectType(array $schema, int $indent, ?string $owner, int $depth): string
    {
        $properties = $schema['properties'] ?? [];
        $extra = $schema['additionalProperties'] ?? null;
        if (!is_array($properties) || $properties === []) {
            if (is_array($extra) && $extra !== []) {
                return 'array<string, ' . $this->type($extra, $indent, $owner, $depth + 1) . '>';
            }

            return 'array<string, mixed>';
        }
        $required = is_array($schema['required'] ?? null) ? $schema['required'] : [];
        $fields = [];
        foreach ($properties as $key => $property) {
            $fields[(string) $key] = [
                'optional' => !in_array($key, $required, true),
                'type' => $this->type($property, $indent + 1, $owner, $depth + 1),
            ];
        }

        return $this->shape($fields, $indent, $extra === true || (is_array($extra) && $extra !== []));
    }

    /**
     * @param array<string, mixed> $schema
     */
    private function mergedAllOf(array $schema, int $indent, ?string $owner, int $depth): string
    {
        $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
        $required = is_array($schema['required'] ?? null) ? $schema['required'] : [];
        foreach ($schema['allOf'] as $member) {
            $resolved = $this->deref($member);
            if (!$this->isArrayLike($resolved) || isset($resolved['allOf']) || self::shapeUnion($resolved) !== null) {
                return 'mixed';
            }
            if (($resolved['type'] ?? 'object') === 'array') {
                return 'mixed';
            }
            $properties += is_array($resolved['properties'] ?? null) ? $resolved['properties'] : [];
            $required = array_merge($required, is_array($resolved['required'] ?? null) ? $resolved['required'] : []);
        }
        $merged = [
            'type' => 'object',
            'properties' => $properties,
            'required' => array_values(array_unique($required)),
        ];

        return $this->objectType($merged, $indent, $owner, $depth);
    }

    /**
     * @param array<string, array{optional: bool, type: string}> $fields
     */
    private function shape(array $fields, int $indent, bool $unsealed = false): string
    {
        $pad = str_repeat('    ', $indent + 1);
        $lines = ['array{'];
        foreach ($fields as $key => $field) {
            $lines[] = $pad . self::shapeKey($key) . ($field['optional'] ? '?' : '') . ': ' . $field['type'] . ',';
        }
        if ($unsealed) {
            $lines[] = $pad . '...<string, mixed>';
        }
        $lines[] = str_repeat('    ', $indent) . '}';

        return implode("\n", $lines);
    }

    private static function shapeKey(string $key): string
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $key) || preg_match('/^(0|[1-9][0-9]{0,8})$/', $key)) {
            return $key;
        }

        return "'" . str_replace(['\\', "'"], ['\\\\', "\\'"], $key) . "'";
    }

    private function renderSchemas(): string
    {
        $doc = [
            'Request and response shapes from the FreeAstroAPI OpenAPI document, as PHPStan/Psalm type aliases.',
            '',
            'Values are plain PHP arrays at runtime; these aliases only inform static analysis and IDEs.',
            'Import one with `@phpstan-import-type NatalRequest from \\' . $this->namespace . '\\Schemas`.',
            'References that would make an alias circular are widened to `array<array-key, mixed>`.',
            '',
        ];
        foreach ($this->schemas as $name => $schema) {
            $type = $this->type($schema, 0, $name);
            $doc[] = '@phpstan-type ' . $this->aliases[$name] . ' ' . $type;
        }
        $this->used = [];
        $body = "final class Schemas\n{\n    private function __construct()\n    {\n    }\n}\n";

        return $this->file($this->namespace, [], self::docblock($doc, '') . $body);
    }

    // ------------------------------------------------------------------ operations

    private function collectOperations(): void
    {
        $paths = $this->spec['paths'] ?? [];
        if (!is_array($paths) || $paths === []) {
            throw new RuntimeException('spec has no paths');
        }
        ksort($paths);
        $seen = [];
        foreach ($paths as $path => $item) {
            $path = (string) $path;
            if (!is_array($item)) {
                continue;
            }
            $shared = is_array($item['parameters'] ?? null) ? $item['parameters'] : [];
            foreach (self::HTTP_METHODS as $method) {
                $op = $item[$method] ?? null;
                if (!is_array($op)) {
                    continue;
                }
                $id = $op['operationId'] ?? null;
                if (!is_string($id) || $id === '') {
                    throw new RuntimeException(strtoupper($method) . " $path has no operationId");
                }
                if (isset($seen[$id])) {
                    throw new RuntimeException("duplicate operationId $id");
                }
                $seen[$id] = true;
                if ($path === '/natal') {
                    [$version, $segments] = [1, ['natal', 'simple']];
                } elseif (preg_match('#^/api/v(\d+)/(.*)$#', $path, $m)) {
                    $version = (int) $m[1];
                    $segments = array_values(array_filter(explode('/', $m[2]), static fn ($s) => $s !== ''));
                } else {
                    throw new RuntimeException("unexpected public path $path");
                }
                if ($segments === [] || self::isParam($segments[0])) {
                    throw new RuntimeException("path $path has no resource segment");
                }
                $params = [];
                foreach (array_merge(is_array($op['parameters'] ?? null) ? $op['parameters'] : [], $shared) as $p) {
                    $p = $this->resolve($p);
                    $key = ($p['in'] ?? '') . ':' . ($p['name'] ?? '');
                    if (!isset($params[$key])) {
                        $params[$key] = $p;
                    }
                }
                $params = array_values($params);
                $requestBody = $this->resolve($op['requestBody'] ?? null);
                $bodyContent = is_array($requestBody['content'] ?? null) ? $requestBody['content'] : [];
                $bodySchema = null;
                $hasBody = false;
                foreach ($bodyContent as $contentType => $media) {
                    if (self::isJson((string) $contentType)) {
                        $hasBody = true;
                        $bodySchema = is_array($media) ? ($media['schema'] ?? null) : null;
                        break;
                    }
                }
                if (!$hasBody && $bodyContent !== []) {
                    $types = implode(', ', array_keys($bodyContent));
                    throw new RuntimeException("$id: unsupported request content type $types");
                }
                [$jsonTypes, $otherTypes, $jsonSchema] = $this->successContent($op);
                $this->operations[] = [
                    'id' => $id,
                    'method' => strtoupper($method),
                    'path' => $path,
                    'op' => $op,
                    'version' => $version,
                    'resource' => self::snake($segments[0]),
                    'rest' => array_slice($segments, 1),
                    'pathParams' => self::paramsIn($params, 'path'),
                    'queryParams' => self::paramsIn($params, 'query'),
                    'headerParams' => self::paramsIn($params, 'header'),
                    'hasBody' => $hasBody,
                    'body' => $bodySchema,
                    'bodyRequired' => (bool) ($requestBody['required'] ?? false),
                    'jsonTypes' => $jsonTypes,
                    'otherTypes' => $otherTypes,
                    'json' => $jsonSchema,
                ];
            }
        }
        usort($this->operations, static fn ($a, $b) => strcmp($a['id'], $b['id']));
    }

    /**
     * @param list<array<string, mixed>> $params
     * @return list<array<string, mixed>>
     */
    private static function paramsIn(array $params, string $in): array
    {
        return array_values(array_filter($params, static fn ($p) => ($p['in'] ?? '') === $in));
    }

    public static function isJson(string $contentType): bool
    {
        $base = strtolower(trim(explode(';', $contentType)[0]));

        return $base === 'application/json' || str_ends_with($base, '+json');
    }

    /**
     * Content types of the first 2xx response: JSON types, other types, and the JSON schema.
     *
     * @param array<string, mixed> $op
     * @return array{0: list<string>, 1: list<string>, 2: mixed}
     */
    private function successContent(array $op): array
    {
        $responses = is_array($op['responses'] ?? null) ? $op['responses'] : [];
        $codes = array_map('strval', array_keys($responses));
        $codes = array_values(array_filter($codes, static fn ($c) => $c[0] === '2'));
        sort($codes);
        if ($codes === []) {
            return [[], [], null];
        }
        $response = $this->resolve($responses[$codes[0]]);
        $content = is_array($response['content'] ?? null) ? $response['content'] : [];
        ksort($content);
        $json = [];
        $other = [];
        $schema = null;
        foreach ($content as $contentType => $media) {
            $contentType = (string) $contentType;
            if (self::isJson($contentType)) {
                $json[] = $contentType;
                if ($schema === null && is_array($media)) {
                    $schema = $media['schema'] ?? null;
                }
            } else {
                $other[] = $contentType;
            }
        }

        // Text types first, so content negotiation (e.g. a mock server) prefers SVG over PNG.
        usort($other, static fn ($a, $b) => [!self::isText($a), $a] <=> [!self::isText($b), $b]);

        return [$json, $other, $schema];
    }

    public static function isText(string $contentType): bool
    {
        return (bool) preg_match('#^(text/|image/svg\+xml|application/(xml|yaml|x-yaml)\b)|\+xml\b#i', $contentType);
    }

    private function assignNames(): void
    {
        $direct = [];
        foreach ($this->operations as $o) {
            $literal = array_values(array_filter($o['rest'], static fn ($s) => !self::isParam($s)));
            if (count($literal) === 1) {
                $direct[$o['resource'] . '/' . $literal[0]] = true;
            }
        }
        foreach ($this->operations as &$o) {
            $literal = array_values(array_filter($o['rest'], static fn ($s) => !self::isParam($s)));
            $sub = null;
            $nameParts = $literal;
            $first = $o['rest'][0] ?? '';
            if (count($literal) >= 2 && !self::isParam($first) && !isset($direct[$o['resource'] . '/' . $first])) {
                $sub = self::snake($o['rest'][0]);
                $nameParts = array_slice($literal, 1);
            }
            $o['sub'] = $sub;
            $o['baseName'] = $nameParts !== []
                ? self::snake(implode('-', $nameParts))
                : (self::EMPTY_NAME[$o['id']] ?? 'get');
        }
        unset($o);
        $groups = [];
        foreach ($this->operations as $i => $o) {
            $groups[$o['resource'] . '|' . ($o['sub'] ?? '') . '|' . $o['baseName']][] = $i;
        }
        foreach ($groups as $members) {
            $versions = array_map(fn ($i) => $this->operations[$i]['version'], $members);
            if (count(array_unique($versions)) !== count($members)) {
                $ids = array_map(fn ($i) => $this->operations[$i]['id'], $members);
                throw new RuntimeException('name clash: ' . implode(', ', $ids));
            }
            $latest = max($versions);
            foreach ($members as $i) {
                $o = &$this->operations[$i];
                $o['name'] = self::camel($o['baseName']) . ($o['version'] === $latest ? '' : 'V' . $o['version']);
                unset($o);
            }
        }
        $members = [];
        foreach ($this->operations as &$o) {
            $o['accessor'] = array_values(array_filter([
                self::camel($o['resource']),
                $o['sub'] !== null ? self::camel($o['sub']) : null,
                $o['name'],
            ], static fn ($v) => $v !== null));
            $key = strtolower($o['resource'] . '.' . ($o['sub'] ?? '') . '.' . $o['name']);
            if (isset($members[$key])) {
                throw new RuntimeException("method clash on $key ({$members[$key]} and {$o['id']})");
            }
            $members[$key] = $o['id'];
            $top = strtolower($o['resource'] . '.' . ($o['sub'] ?? $o['name']));
            $kind = $o['sub'] !== null ? 'sub' : 'method';
            if (($members['@' . $top] ?? $kind) !== $kind) {
                throw new RuntimeException("member clash on $top");
            }
            $members['@' . $top] = $kind;
        }
        unset($o);
    }

    /**
     * @return array<string, array{
     *     methods: list<array<string, mixed>>,
     *     subs: array<string, list<array<string, mixed>>>,
     * }>
     */
    private function resourceTree(): array
    {
        $tree = [];
        foreach ($this->operations as $o) {
            $tree[$o['resource']] ??= ['methods' => [], 'subs' => []];
            if ($o['sub'] !== null) {
                $tree[$o['resource']]['subs'][$o['sub']][] = $o;
            } else {
                $tree[$o['resource']]['methods'][] = $o;
            }
        }
        ksort($tree);
        foreach ($tree as &$node) {
            ksort($node['subs']);
        }
        unset($node);

        return $tree;
    }

    // ------------------------------------------------------------------ rendering

    /**
     * @param list<string> $lines
     */
    private static function docblock(array $lines, string $indent): string
    {
        while ($lines !== [] && trim((string) end($lines)) === '') {
            array_pop($lines);
        }
        $out = $indent . "/**\n";
        foreach ($lines as $line) {
            foreach (explode("\n", $line) as $part) {
                $part = str_replace('*/', '*\\/', $part);
                $out .= rtrim($indent . ' * ' . $part) . "\n";
            }
        }

        return $out . $indent . " */\n";
    }

    /** @return list<string> */
    private static function prose(string $text): array
    {
        $text = trim(str_replace("\r", '', $text));
        if ($text === '') {
            return [];
        }
        $out = [];
        foreach (explode("\n", $text) as $line) {
            $line = rtrim($line);
            if (str_starts_with(ltrim($line), '@')) {
                $line = (string) preg_replace('/^(\s*)@/', '$1\\@', $line);
            }
            $out[] = strlen($line) > self::WRAP ? wordwrap($line, self::WRAP) : $line;
        }

        return explode("\n", implode("\n", $out));
    }

    /**
     * @param list<string> $imports
     */
    private function file(string $namespace, array $imports, string $body): string
    {
        $out = "<?php\n\n/**\n * Generated by generator/generate.php from spec/freeastro.json. Do not edit.\n */\n\n";
        $out .= "declare(strict_types=1);\n\nnamespace $namespace;\n\n";
        if ($imports !== []) {
            sort($imports);
            foreach (array_unique($imports) as $import) {
                $out .= "use $import;\n";
            }
            $out .= "\n";
        }

        return $out . $body;
    }

    /**
     * @param array<string, string> $subs property => class (relative to $namespace)
     * @param list<array<string, mixed>> $ops
     */
    private function renderResource(string $namespace, string $class, string $accessor, array $subs, array $ops): string
    {
        $this->used = [];
        $methods = [];
        foreach ($ops as $o) {
            $methods[] = $this->renderMethod($o);
        }
        $imports = [];
        if ($ops !== []) {
            $imports = [
                self::RUNTIME_NAMESPACE . '\\Exception\\FreeAstroException',
                self::RUNTIME_NAMESPACE . '\\RequestOptions',
            ];
        }
        $imports[] = self::RUNTIME_NAMESPACE . '\\Internal\\Transport';
        $classDoc = [];
        if ($this->used !== []) {
            $imports[] = $this->namespace . '\\Schemas';
            $aliases = array_keys($this->used);
            sort($aliases);
            foreach ($aliases as $alias) {
                $classDoc[] = "@phpstan-import-type $alias from Schemas";
            }
        }
        $imports = array_values(array_filter(
            $imports,
            static fn ($i) => substr($i, 0, (int) strrpos($i, '\\')) !== $namespace,
        ));
        $intro = ["Operations reached through `$accessor`."];
        $body = self::docblock($classDoc === [] ? $intro : array_merge($intro, [''], $classDoc), '');
        $body .= "final class $class\n{\n";
        foreach ($subs as $property => $subClass) {
            $body .= "    public readonly $subClass \$$property;\n\n";
        }
        if ($ops !== []) {
            $body .= "    public function __construct(private readonly Transport \$transport)\n    {\n";
        } else {
            $body .= "    public function __construct(Transport \$transport)\n    {\n";
        }
        foreach ($subs as $property => $subClass) {
            $body .= "        \$this->$property = new $subClass(\$transport);\n";
        }
        $body .= "    }\n";
        foreach ($methods as $method) {
            $body .= "\n" . $method;
        }
        $body .= "}\n";

        return $this->file($namespace, $imports, $body);
    }

    /**
     * @param list<string> $taken
     */
    private static function variable(string $name, array $taken): string
    {
        $var = self::camel($name);
        if ($var === '' || ctype_digit($var[0])) {
            $var = 'param' . ucfirst($var);
        }
        while (in_array($var, $taken, true)) {
            $var .= 'Param';
        }

        return $var;
    }

    /**
     * @param array<string, mixed> $o
     */
    private function renderMethod(array $o): string
    {
        $op = $o['op'];
        $doc = [];
        $summary = trim((string) ($op['summary'] ?? '')) ?: $o['id'];
        $doc = array_merge($doc, self::prose($summary));
        $description = trim(explode("\n\n", str_replace("\r", '', (string) ($op['description'] ?? '')))[0]);
        if ($description !== '' && $description !== $summary) {
            $doc[] = '';
            $doc = array_merge($doc, self::prose($description));
        }
        $doc[] = '';
        $doc[] = '`' . $o['method'] . ' ' . $o['path'] . '`';

        $args = [];
        $params = [];
        $taken = ['body', 'query', 'options', 'this', 'result'];
        $pathMap = [];
        foreach ($o['pathParams'] as $p) {
            $var = self::variable((string) $p['name'], $taken);
            $taken[] = $var;
            $type = $this->type($p['schema'] ?? null, 0);
            $native = match ($type) {
                'int' => 'int',
                'string' => 'string',
                default => 'string|int',
            };
            $args[] = "$native \$$var";
            $description = isset($p['description']) ? ' ' . self::oneLine((string) $p['description']) : '';
            $params[] = "@param $native \$$var" . $description;
            $pathMap[] = self::export((string) $p['name']) . " => \$$var";
        }
        $queryRequired = false;
        $queryFields = [];
        foreach ($o['queryParams'] as $p) {
            $required = (bool) ($p['required'] ?? false);
            $queryRequired = $queryRequired || $required;
            $type = $this->type($p['schema'] ?? null, 1);
            if (!$required && $type !== 'mixed') {
                $type = self::union([$type, 'null']);
            }
            $queryFields[(string) $p['name']] = ['optional' => !$required, 'type' => $type];
        }
        if ($o['hasBody']) {
            $bodyType = $this->type($o['body'], 0);
            $native = $this->isArrayLike($o['body']) ? 'array' : 'mixed';
            if ($o['bodyRequired']) {
                $args[] = "$native \$body";
            } elseif ($queryRequired) {
                $native = $native === 'mixed' ? 'mixed' : '?array';
                $args[] = "$native \$body";
                $bodyType = self::union([$bodyType, 'null']);
            } else {
                $native = $native === 'mixed' ? 'mixed' : '?array';
                $args[] = "$native \$body = null";
                $bodyType = self::union([$bodyType, 'null']);
            }
            $params[] = "@param $bodyType \$body";
        }
        if ($queryFields !== []) {
            $args[] = $queryRequired ? 'array $query' : 'array $query = []';
            $params[] = '@param ' . $this->shape($queryFields, 0) . ' $query';
        }
        $args[] = '?RequestOptions $options = null';
        $params[] = '@param RequestOptions|null $options';

        $json = $o['jsonTypes'] !== [];
        $other = $o['otherTypes'];
        if ($json && $other === []) {
            $kind = 'json';
            $docReturn = $this->type($o['json'], 0);
            $native = $docReturn !== 'mixed' && $this->isArrayLike($o['json']) ? 'array' : 'mixed';
            $accept = 'application/json';
        } elseif (!$json && $other !== []) {
            $kind = 'text';
            $docReturn = 'string';
            $native = 'string';
            $accept = implode(', ', $other);
        } else {
            $kind = 'call';
            $docReturn = $json ? self::union([$this->type($o['json'], 0), 'string']) : 'mixed';
            $native = 'mixed';
            $accept = implode(', ', array_merge($o['jsonTypes'], $other)) ?: 'application/json';
        }
        if ($other !== []) {
            $doc[] = '';
            $doc[] = 'Returns the ' . implode(' or ', $other) . ' response body as a string'
                . ($json ? ' (JSON responses are decoded)' : '') . '; binary formats are raw bytes.';
        }
        foreach ($o['headerParams'] as $p) {
            if (strtolower((string) $p['name']) === 'idempotency-key') {
                $doc[] = '';
                $doc[] = 'Pass `new RequestOptions(idempotencyKey: ...)` to send the Idempotency-Key header.';
            }
        }
        $doc[] = '';
        $doc = array_merge($doc, $params);
        $doc[] = '';
        $doc[] = "@return $docReturn";
        $doc[] = '';
        $doc[] = '@throws FreeAstroException';
        if (!empty($op['deprecated'])) {
            $doc[] = '';
            $doc[] = '@deprecated This operation is deprecated by the API.';
        }

        $callArgs = [
            self::export($o['method']),
            self::export($o['path']),
            $pathMap === [] ? '[]' : '[' . implode(', ', $pathMap) . ']',
            $queryFields !== [] ? '$query' : '[]',
            $o['hasBody'] ? '$body' : 'null',
            '$options',
        ];
        if ($accept !== 'application/json') {
            $callArgs[] = self::export($accept);
        }
        $callArgs[] = 'operationId: ' . self::export($o['id']);
        $call = "\$this->transport->$kind(" . implode(', ', $callArgs) . ')';
        if (strlen('        $result = ' . $call . ';') > self::MAX_LINE) {
            $call = "\$this->transport->$kind(\n            " . implode(",\n            ", $callArgs) . ",\n        )";
        }

        $signature = "    public function {$o['name']}(" . implode(', ', $args) . "): $native";
        if (strlen($signature) > self::MAX_LINE) {
            $signature = "    public function {$o['name']}(\n        " . implode(",\n        ", $args)
                . ",\n    ): $native {\n";
        } else {
            $signature .= "\n    {\n";
        }
        $out = self::docblock($doc, '    ') . $signature;
        if ($native === 'array' || ($kind === 'call' && $docReturn !== 'mixed')) {
            if (str_contains($docReturn, "\n")) {
                $out .= self::docblock(["@var $docReturn \$result"], '        ');
            } else {
                $out .= "        /** @var $docReturn \$result */\n";
            }
            $out .= "        \$result = $call;\n\n        return \$result;\n";
        } else {
            $out .= "        return $call;\n";
        }

        return $out . "    }\n";
    }

    private static function oneLine(string $text): string
    {
        $text = trim((string) preg_replace('/\s+/', ' ', $text));

        return strlen($text) > 80 ? rtrim(substr($text, 0, 77)) . '...' : $text;
    }

    /**
     * @param list<string> $resources
     */
    private function renderClientResources(array $resources): string
    {
        $doc = [
            'Resource properties of the FreeAstro client, one per top-level API path segment.',
            '',
            'Extended by FreeAstro; not meant to be used directly.',
        ];
        $body = self::docblock($doc, '') . "abstract class ClientResources\n{\n";
        foreach ($resources as $resource) {
            $class = 'Resources\\' . self::pascal($resource) . 'Resource';
            $body .= "    public readonly $class \$" . self::camel($resource) . ";\n\n";
        }
        $body .= "    protected function __construct(Transport \$transport)\n    {\n";
        foreach ($resources as $resource) {
            $class = 'Resources\\' . self::pascal($resource) . 'Resource';
            $body .= '        $this->' . self::camel($resource) . " = new $class(\$transport);\n";
        }
        $body .= "    }\n}\n";

        return $this->file($this->namespace, [self::RUNTIME_NAMESPACE . '\\Internal\\Transport'], $body);
    }

    private function renderOperations(): string
    {
        $shape = "array{\n *     method: string,\n *     path: string,\n *     accessor: non-empty-list<string>,\n"
            . " *     hasBody: bool,\n *     pathParams: list<string>,\n *     requiredQuery: list<string>,\n"
            . " *     responseTypes: list<string>,\n *     deprecated: bool,\n * }";
        $rows = [];
        foreach ($this->operations as $o) {
            $required = array_values(array_map(
                static fn ($p) => (string) $p['name'],
                array_filter($o['queryParams'], static fn ($p) => (bool) ($p['required'] ?? false)),
            ));
            $fields = [
                'method' => $o['method'],
                'path' => $o['path'],
                'accessor' => $o['accessor'],
                'hasBody' => $o['hasBody'],
                'pathParams' => array_map(static fn ($p) => (string) $p['name'], $o['pathParams']),
                'requiredQuery' => $required,
                'responseTypes' => array_merge($o['jsonTypes'], $o['otherTypes']),
                'deprecated' => !empty($o['op']['deprecated']),
            ];
            $row = '        ' . self::export($o['id']) . " => [\n";
            foreach ($fields as $key => $value) {
                $row .= '            ' . self::export($key) . ' => ' . self::export($value) . ",\n";
            }
            $rows[] = $row . '        ],';
        }
        $doc = self::docblock([
            'Every public operation in the OpenAPI document and the client method that calls it.',
            '',
            '`accessor` is the property path from the client, ending with the method name:',
            "`['western', 'natal', 'insights']` is `\$client->western->natal->insights(...)`.",
        ], '');
        $body = $doc . "final class Operations\n{\n";
        $body .= '    public const COUNT = ' . count($this->operations) . ";\n\n";
        $body .= "    /**\n     * @var array<string, " . str_replace("\n *", "\n     *", $shape) . ">\n     */\n";
        $body .= "    public const ALL = [\n" . implode("\n", $rows) . "\n    ];\n\n";
        $body .= "    private function __construct()\n    {\n    }\n}\n";

        return $this->file($this->namespace, [], $body);
    }
}
