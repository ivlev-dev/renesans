<?php

declare(strict_types=1);

namespace Renesans\Reflection\Tests;

require_once __DIR__ . '/Fixtures/autoload.php';

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Reflection\AttributeMetadata;
use Renesans\Reflection\Exception\MetadataException;
use Renesans\Reflection\Internal\ValueCodec;
use Renesans\Reflection\PropertyMetadata;
use Renesans\Reflection\ReflectionCache;
use Renesans\Reflection\Tests\Fixtures\FixtureStatus;
use Renesans\Reflection\Tests\Fixtures\InjectionProbe;
use Renesans\Reflection\Tests\Fixtures\MarkerAttribute;
use Renesans\Reflection\Tests\Fixtures\ObjectDefaultFixture;

final class ValueCodecTest extends TestCase
{
    #[Test]
    public function itRoundTripsScalarsArraysAndEnums(): void
    {
        $value = [
            'null' => null,
            'bool' => true,
            'int' => 42,
            'float' => 1.5,
            'string' => 'text',
            'nested' => ['list' => [1, 2, 3]],
            '___renesans_reflection_value___' => 'reserved-key',
            'enum' => FixtureStatus::Active,
        ];

        $encoded = ValueCodec::encode($value);

        self::assertSame($value, ValueCodec::decode($encoded));
        self::assertSame($value, ValueCodec::decode($encoded, []));
    }

    #[Test]
    public function itRejectsDisallowedObjectsWithoutInstantiatingThem(): void
    {
        $probe = new InjectionProbe();
        $encoded = ValueCodec::encode($probe);
        unset($probe);
        gc_collect_cycles();
        InjectionProbe::$wakeups = 0;
        InjectionProbe::$destructs = 0;

        try {
            ValueCodec::decode($encoded);
            self::fail('Expected MetadataException for a disallowed object');
        } catch (MetadataException) {
            self::addToAssertionCount(1);
        }

        try {
            AttributeMetadata::fromArray([
                'name' => MarkerAttribute::class,
                'arguments' => [$encoded],
            ]);
            self::fail('Expected MetadataException for a disallowed attribute argument');
        } catch (MetadataException) {
            self::addToAssertionCount(1);
        }

        try {
            PropertyMetadata::fromArray([
                'name' => 'value',
                'declaringClass' => ObjectDefaultFixture::class,
                'hasDefaultValue' => true,
                'defaultValue' => $encoded,
            ]);
            self::fail('Expected MetadataException for a disallowed default value');
        } catch (MetadataException) {
            self::addToAssertionCount(1);
        }

        self::assertSame(0, InjectionProbe::$wakeups);
        self::assertSame(0, InjectionProbe::$destructs);
    }

    #[Test]
    public function itDecodesObjectsOnlyWhenExplicitlyAllowed(): void
    {
        $object = new \stdClass();
        $object->name = 'metadata';
        $encoded = ValueCodec::encode($object);

        try {
            ValueCodec::decode($encoded);
            self::fail('Expected MetadataException for a disallowed object');
        } catch (MetadataException) {
            self::addToAssertionCount(1);
        }

        self::assertEquals($object, ValueCodec::decode($encoded, [\stdClass::class]));

        $metadata = AttributeMetadata::fromArray([
            'name' => MarkerAttribute::class,
            'arguments' => [$encoded],
        ], [\stdClass::class]);
        self::assertEquals($object, $metadata->arguments[0]);
    }

    #[Test]
    public function itPersistsObjectDefaultValuesWhenTheirClassIsAllowed(): void
    {
        $dir = sys_get_temp_dir() . '/renesans-reflection-value-codec-' . bin2hex(random_bytes(8));

        try {
            $cache = new ReflectionCache($dir, [\stdClass::class]);
            $metadata = $cache->class(ObjectDefaultFixture::class);
            $defaultValue = $metadata->getMethod('withObjectDefault')?->parameters[0]->defaultValue;

            self::assertInstanceOf(\stdClass::class, $defaultValue);

            $files = glob($dir . '/renesans_reflection_*.cache');
            self::assertIsArray($files);
            self::assertCount(1, $files);

            $withoutAllowlist = new ReflectionCache($dir);
            self::assertFalse($withoutAllowlist->hasClass(ObjectDefaultFixture::class));

            $second = new ReflectionCache($dir, [\stdClass::class]);
            self::assertTrue($second->hasClass(ObjectDefaultFixture::class));
            $fromFile = $second->class(ObjectDefaultFixture::class);
            self::assertEquals($metadata, $fromFile);
            self::assertInstanceOf(
                \stdClass::class,
                $fromFile->getMethod('withObjectDefault')?->parameters[0]->defaultValue,
            );
        } finally {
            $files = glob($dir . '/*');
            if (is_array($files)) {
                foreach ($files as $file) {
                    if (is_file($file)) {
                        @unlink($file);
                    }
                }
            }
            @rmdir($dir);
        }
    }
}
