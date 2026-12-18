<?php

declare(strict_types=1);

namespace Renesans\Reflection\Tests;

require_once __DIR__ . '/Fixtures/autoload.php';

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Reflection\AttributeMetadata;
use Renesans\Reflection\ReflectionCache;
use Renesans\Reflection\Tests\Fixtures\AnotherAttribute;
use Renesans\Reflection\Tests\Fixtures\ChildFixture;
use Renesans\Reflection\Tests\Fixtures\FixtureStatus;
use Renesans\Reflection\Tests\Fixtures\MarkerAttribute;
use Renesans\Reflection\Tests\Fixtures\PlainFixture;

final class AttributeMetadataTest extends TestCase
{
    #[Test]
    public function itInstantiatesWithPositionalAndNamedArguments(): void
    {
        $cache = new ReflectionCache();
        $attributes = $cache->class(ChildFixture::class)->getAttributes(MarkerAttribute::class);
        self::assertCount(2, $attributes);

        $positional = $attributes[0]->instantiate();
        self::assertInstanceOf(MarkerAttribute::class, $positional);
        self::assertSame('first', $positional->name);
        self::assertSame(1, $positional->priority);
        self::assertNull($positional->extra);

        $named = $attributes[1]->instantiate();
        self::assertInstanceOf(MarkerAttribute::class, $named);
        self::assertSame('second', $named->name);
        self::assertSame(2, $named->priority);
        self::assertSame(FixtureStatus::Active, $named->extra);
    }

    #[Test]
    public function itInstantiatesRepeatablePropertyAttributesAndReadsArguments(): void
    {
        $cache = new ReflectionCache();
        $property = $cache->property(PlainFixture::class, 'plain');
        self::assertCount(2, $property->attributes);

        foreach ($property->attributes as $attribute) {
            self::assertSame(AnotherAttribute::class, $attribute->name);
        }

        $first = $property->attributes[0]->instantiate();
        self::assertInstanceOf(AnotherAttribute::class, $first);
        self::assertSame('one', $first->value);
        self::assertSame('one', $property->attributes[0]->getArgument(0));

        $second = $property->attributes[1]->instantiate();
        self::assertInstanceOf(AnotherAttribute::class, $second);
        self::assertSame('two', $second->value);
        self::assertSame('two', $property->attributes[1]->getArgument('value'));
    }

    #[Test]
    public function itReturnsDefaultForMissingArgumentAndSupportsDirectConstruction(): void
    {
        $metadata = new AttributeMetadata(MarkerAttribute::class, ['name' => 'direct', 'priority' => 5]);
        self::assertSame('direct', $metadata->getArgument('name'));
        self::assertSame('fallback', $metadata->getArgument('unknown', 'fallback'));
        self::assertNull($metadata->getArgument('unknown'));

        $instance = $metadata->instantiate();
        self::assertInstanceOf(MarkerAttribute::class, $instance);
        self::assertSame('direct', $instance->name);
        self::assertSame(5, $instance->priority);
    }
}
