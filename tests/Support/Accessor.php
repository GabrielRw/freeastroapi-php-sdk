<?php

declare(strict_types=1);

namespace FreeAstroApi\Sdk\Tests\Support;

use PHPUnit\Framework\Assert;

final class Accessor
{
    /**
     * Follows resource properties from the client (`['western', 'natal']` is `$client->western->natal`).
     *
     * @param list<string> $path
     */
    public static function resolve(object $root, array $path): object
    {
        $target = $root;
        foreach ($path as $property) {
            Assert::assertTrue(property_exists($target, $property), 'missing resource ' . $property);
            $target = $target->{$property};
            Assert::assertIsObject($target);
        }

        return $target;
    }
}
