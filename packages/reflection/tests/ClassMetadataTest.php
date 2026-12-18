<?php

declare(strict_types=1);

namespace Renesans\Reflection\Tests;

require_once __DIR__ . '/Fixtures/autoload.php';

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Reflection\AttributeMetadata;
use Renesans\Reflection\Exception\ClassNotFoundException;
use Renesans\Reflection\ReflectionCache;
use Renesans\Reflection\Tests\Fixtures\AbstractFixture;
use Renesans\Reflection\Tests\Fixtures\BaseFixture;
use Renesans\Reflection\Tests\Fixtures\ChildFixture;
use Renesans\Reflection\Tests\Fixtures\FixtureInterface;
use Renesans\Reflection\Tests\Fixtures\FixtureStatus;
use Renesans\Reflection\Tests\Fixtures\FixtureSuit;
use Renesans\Reflection\Tests\Fixtures\FixtureTrait;
use Renesans\Reflection\Tests\Fixtures\FinalFixture;

final class ClassMetadataTest extends TestCase
{
    #[Test]
    public function itDescribesConcreteClass(): void
    {
        $cache = new ReflectionCache();
        $metadata = $cache->class(ChildFixture::class);

        self::assertSame(ChildFixture::class, $metadata->name);
        self::assertSame('Renesans\\Reflection\\Tests\\Fixtures', $metadata->namespace);
        self::assertSame('ChildFixture', $metadata->shortName);
        self::assertSame(realpath(__DIR__ . '/Fixtures/Classes.php'), $metadata->fileName);
        self::assertFalse($metadata->isAbstract);
        self::assertTrue($metadata->isFinal);
        self::assertFalse($metadata->isInterface);
        self::assertFalse($metadata->isTrait);
        self::assertFalse($metadata->isEnum);
        self::assertTrue($metadata->isInstantiable);
        self::assertSame(BaseFixture::class, $metadata->parent);
        self::assertContains(FixtureInterface::class, $metadata->interfaces);
        self::assertSame([FixtureTrait::class], $metadata->traits);
    }

    #[Test]
    public function itDescribesConstructorMethodsPropertiesAndAttributes(): void
    {
        $cache = new ReflectionCache();
        $metadata = $cache->class(ChildFixture::class);

        self::assertNotNull($metadata->constructor);
        self::assertSame('__construct', $metadata->constructor->name);
        self::assertSame(BaseFixture::class, $metadata->constructor->declaringClass);
        self::assertTrue($metadata->constructor->isConstructor);
        self::assertCount(1, $metadata->constructor->parameters);
        self::assertSame('baseArg', $metadata->constructor->parameters[0]->name);

        $ownMethod = $metadata->getMethod('overriddenMethod');
        self::assertNotNull($ownMethod);
        self::assertSame('overriddenMethod', $ownMethod->name);
        self::assertSame(ChildFixture::class, $ownMethod->declaringClass);
        self::assertSame($ownMethod, $metadata->getMethod('OVERRIDDENMETHOD'));
        self::assertNotNull($metadata->getMethod('traitMethod'));
        self::assertNull($metadata->getMethod('interfaceMethod'));
        self::assertArrayHasKey('overriddenMethod', $metadata->methods);

        $ownProperty = $metadata->getProperty('overridden');
        self::assertNotNull($ownProperty);
        self::assertSame('overridden', $ownProperty->name);
        self::assertSame(ChildFixture::class, $ownProperty->declaringClass);
        self::assertTrue($ownProperty->isPublic);
        self::assertTrue($ownProperty->hasDefaultValue);
        self::assertSame('child', $ownProperty->defaultValue);
        self::assertSame($ownProperty, $metadata->getProperty('OVERRIDDEN'));
        self::assertArrayHasKey('overridden', $metadata->properties);
        self::assertNull($metadata->getProperty('parentProp'));

        self::assertCount(2, $metadata->attributes);
        self::assertTrue($metadata->hasAttribute('Renesans\\Reflection\\Tests\\Fixtures\\MarkerAttribute'));
        self::assertFalse($metadata->hasAttribute('MissingAttribute'));
        $first = $metadata->getAttribute('Renesans\\Reflection\\Tests\\Fixtures\\MarkerAttribute');
        self::assertInstanceOf(AttributeMetadata::class, $first);
        self::assertSame('first', $first->arguments[0]);
        self::assertSame(1, $first->arguments[1]);
        self::assertCount(2, $metadata->getAttributes('\\Renesans\\Reflection\\Tests\\Fixtures\\MarkerAttribute'));
        $second = $metadata->getAttributes('Renesans\\Reflection\\Tests\\Fixtures\\MarkerAttribute')[1];
        self::assertSame('second', $second->arguments['name']);
        self::assertSame(2, $second->arguments['priority']);
        self::assertSame(FixtureStatus::Active, $second->arguments['extra']);
        self::assertNull($metadata->getAttribute('MissingAttribute'));
    }

    #[Test]
    public function itDescribesInterfaceTraitAbstractFinalAndEnum(): void
    {
        $cache = new ReflectionCache();

        $interface = $cache->class(FixtureInterface::class);
        self::assertTrue($interface->isInterface);
        self::assertFalse($interface->isInstantiable);
        self::assertTrue($interface->isAbstract);
        self::assertNotNull($interface->getMethod('interfaceMethod'));
        self::assertTrue($interface->getMethod('interfaceMethod')->isAbstract);

        $trait = $cache->class(FixtureTrait::class);
        self::assertTrue($trait->isTrait);
        self::assertFalse($trait->isInstantiable);
        self::assertNotNull($trait->getMethod('traitMethod'));
        self::assertNotNull($trait->getProperty('traitProp'));

        $abstract = $cache->class(AbstractFixture::class);
        self::assertTrue($abstract->isAbstract);
        self::assertFalse($abstract->isInstantiable);
        self::assertFalse($abstract->isFinal);

        $final = $cache->class(FinalFixture::class);
        self::assertTrue($final->isFinal);
        self::assertFalse($final->isAbstract);
        self::assertTrue($final->isInstantiable);

        $enum = $cache->class(FixtureSuit::class);
        self::assertTrue($enum->isEnum);
        self::assertFalse($enum->isInstantiable);
        self::assertNotNull($enum->getMethod('color'));
    }

    #[Test]
    public function itNormalizesLeadingBackslashAndCachesInMemory(): void
    {
        $cache = new ReflectionCache();

        $first = $cache->class(ChildFixture::class);
        $second = $cache->class('\\' . ChildFixture::class);

        self::assertSame($first, $second);
        self::assertSame(ChildFixture::class, $second->name);
        self::assertTrue($cache->hasClass('\\' . ChildFixture::class));
    }

    #[Test]
    public function itThrowsForUnknownClass(): void
    {
        $cache = new ReflectionCache();

        $this->expectException(ClassNotFoundException::class);
        $cache->class('Renesans\\Reflection\\Tests\\Fixtures\\DoesNotExist');
    }
}
