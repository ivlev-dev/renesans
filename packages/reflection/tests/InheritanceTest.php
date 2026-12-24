<?php

declare(strict_types=1);

namespace Renesans\Reflection\Tests;

require_once __DIR__ . '/Fixtures/autoload.php';

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Reflection\Exception\ClassNotFoundException;
use Renesans\Reflection\Exception\MemberNotFoundException;
use Renesans\Reflection\ReflectionCache;
use Renesans\Reflection\Tests\Fixtures\BaseFixture;
use Renesans\Reflection\Tests\Fixtures\ChildFixture;
use Renesans\Reflection\Tests\Fixtures\FixtureInterface;

final class InheritanceTest extends TestCase
{
    #[Test]
    public function itResolvesInheritedInterfaceTraitAndOverriddenMethods(): void
    {
        $cache = new ReflectionCache();

        $interfaceMethod = $cache->method(ChildFixture::class, 'interfaceMethod');
        self::assertSame('interfaceMethod', $interfaceMethod->name);
        self::assertSame(BaseFixture::class, $interfaceMethod->declaringClass);
        self::assertTrue($interfaceMethod->isPublic);

        $caseInsensitive = $cache->method(ChildFixture::class, 'INTERFACEMETHOD');
        self::assertSame($interfaceMethod, $caseInsensitive);
        self::assertSame('interfaceMethod', $caseInsensitive->name);

        $traitMethod = $cache->method(ChildFixture::class, 'traitMethod');
        self::assertSame('traitMethod', $traitMethod->name);
        self::assertSame(ChildFixture::class, $traitMethod->declaringClass);

        $parentMethod = $cache->method(ChildFixture::class, 'parentMethod');
        self::assertSame('parentMethod', $parentMethod->name);
        self::assertSame(BaseFixture::class, $parentMethod->declaringClass);

        $overridden = $cache->method(ChildFixture::class, 'overriddenMethod');
        self::assertSame('overriddenMethod', $overridden->name);
        self::assertSame(ChildFixture::class, $overridden->declaringClass);

        $protected = $cache->method(ChildFixture::class, 'parentProtected');
        self::assertTrue($protected->isProtected);
        self::assertSame(BaseFixture::class, $protected->declaringClass);

        $interfaceOwn = $cache->method(FixtureInterface::class, 'interfaceMethod');
        self::assertTrue($interfaceOwn->isAbstract);
    }

    #[Test]
    public function itResolvesInheritedAndOwnProperties(): void
    {
        $cache = new ReflectionCache();

        $inherited = $cache->property(ChildFixture::class, 'parentProp');
        self::assertSame('parentProp', $inherited->name);
        self::assertSame(BaseFixture::class, $inherited->declaringClass);
        self::assertTrue($inherited->isProtected);
        self::assertTrue($inherited->hasDefaultValue);
        self::assertSame(1, $inherited->defaultValue);

        $own = $cache->property(ChildFixture::class, 'overridden');
        self::assertSame(ChildFixture::class, $own->declaringClass);
        self::assertSame('child', $own->defaultValue);

        $caseInsensitive = $cache->property(ChildFixture::class, 'PARENTPROP');
        self::assertSame($inherited, $caseInsensitive);

        $traitProperty = $cache->property(ChildFixture::class, 'traitProp');
        self::assertSame('traitProp', $traitProperty->name);
        self::assertSame(5, $traitProperty->defaultValue);

        $ownPrivate = $cache->property(BaseFixture::class, 'parentPrivateProp');
        self::assertSame('parentPrivateProp', $ownPrivate->name);
        self::assertSame(BaseFixture::class, $ownPrivate->declaringClass);
        self::assertTrue($ownPrivate->isPrivate);
    }

    #[Test]
    public function itDoesNotExposeParentPrivatePropertyThroughChildClass(): void
    {
        $cache = new ReflectionCache();

        try {
            $cache->property(ChildFixture::class, 'parentPrivateProp');
            self::fail('Parent private property must not be exposed for child class');
        } catch (MemberNotFoundException) {
            self::addToAssertionCount(1);
        }

        $cache->warmUp([ChildFixture::class]);

        try {
            $cache->property(ChildFixture::class, 'parentPrivateProp');
            self::fail('Parent private property must not be exposed after warmUp');
        } catch (MemberNotFoundException) {
            self::addToAssertionCount(1);
        }
    }

    #[Test]
    public function itThrowsMemberNotFoundForMissingMembers(): void
    {
        $cache = new ReflectionCache();

        try {
            $cache->method(ChildFixture::class, 'doesNotExist');
            self::fail('Expected MemberNotFoundException');
        } catch (MemberNotFoundException) {
            self::addToAssertionCount(1);
        }

        try {
            $cache->method(ChildFixture::class, 'parentPrivate');
            self::fail('Expected MemberNotFoundException');
        } catch (MemberNotFoundException) {
            self::addToAssertionCount(1);
        }

        $this->expectException(MemberNotFoundException::class);
        $cache->property(ChildFixture::class, 'doesNotExist');
    }

    #[Test]
    public function itThrowsMemberNotFoundForMissingProperty(): void
    {
        $cache = new ReflectionCache();

        $this->expectException(MemberNotFoundException::class);
        $cache->property(ChildFixture::class, 'missingProperty');
    }

    #[Test]
    public function itThrowsClassNotFoundForHierarchyLookups(): void
    {
        $cache = new ReflectionCache();

        try {
            $cache->method('Renesans\\Reflection\\Tests\\Fixtures\\Missing', 'foo');
            self::fail('Expected ClassNotFoundException');
        } catch (ClassNotFoundException) {
            self::addToAssertionCount(1);
        }

        $this->expectException(ClassNotFoundException::class);
        $cache->property('Renesans\\Reflection\\Tests\\Fixtures\\Missing', 'foo');
    }
}
