<?php

declare(strict_types=1);

namespace Renesans\Reflection\Tests;

require_once __DIR__ . '/Fixtures/autoload.php';

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Reflection\Exception\MemberNotFoundException;
use Renesans\Reflection\ReflectionCache;

final class FunctionMetadataTest extends TestCase
{
    #[Test]
    public function itDescribesNamespacedFunction(): void
    {
        $cache = new ReflectionCache();
        $metadata = $cache->function('Renesans\\Reflection\\Tests\\Fixtures\\fixtureFunction');

        self::assertSame('Renesans\\Reflection\\Tests\\Fixtures\\fixtureFunction', $metadata->name);
        self::assertSame('Renesans\\Reflection\\Tests\\Fixtures', $metadata->namespace);
        self::assertSame('fixtureFunction', $metadata->shortName);
        self::assertCount(2, $metadata->parameters);

        $first = $metadata->parameters[0];
        self::assertSame('a', $first->name);
        self::assertSame(0, $first->position);
        $firstType = $first->type;
        self::assertNotNull($firstType);
        self::assertSame('int', $firstType->name);
        self::assertTrue($firstType->isBuiltin);
        self::assertFalse($first->isOptional);
        self::assertFalse($first->hasDefaultValue);

        $second = $metadata->parameters[1];
        self::assertSame('b', $second->name);
        $secondType = $second->type;
        self::assertNotNull($secondType);
        self::assertSame('string', $secondType->name);
        self::assertTrue($secondType->allowsNull);
        self::assertTrue($second->isOptional);
        self::assertTrue($second->hasDefaultValue);
        self::assertNull($second->defaultValue);

        self::assertSame('string', $metadata->returnType?->name);
        self::assertCount(1, $metadata->attributes);
        self::assertSame('fn', $metadata->attributes[0]->getArgument(0));
        self::assertSame(9, $metadata->attributes[0]->getArgument('priority'));

        $leadingSlash = $cache->function('\\Renesans\\Reflection\\Tests\\Fixtures\\fixtureFunction');
        self::assertSame($metadata, $leadingSlash);
    }

    #[Test]
    public function itDescribesGlobalFunction(): void
    {
        $cache = new ReflectionCache();
        $metadata = $cache->function('renesans_global_fixture_function');

        self::assertSame('renesans_global_fixture_function', $metadata->name);
        self::assertNull($metadata->namespace);
        self::assertSame('renesans_global_fixture_function', $metadata->shortName);
        self::assertCount(1, $metadata->parameters);
        self::assertSame(5, $metadata->parameters[0]->defaultValue);
        self::assertTrue($metadata->parameters[0]->hasDefaultValue);
        self::assertSame('int', $metadata->returnType?->name);
        self::assertSame([], $metadata->attributes);
    }

    #[Test]
    public function itThrowsForMissingFunction(): void
    {
        $cache = new ReflectionCache();

        $this->expectException(MemberNotFoundException::class);
        $cache->function('renesans_missing_fixture_function');
    }
}
