<?php

declare(strict_types=1);

namespace Renesans\Reflection\Tests;

require_once __DIR__ . '/Fixtures/autoload.php';

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Reflection\Exception\ClassNotFoundException;
use Renesans\Reflection\ReflectionCache;
use Renesans\Reflection\Tests\Fixtures\ChildFixture;
use Renesans\Reflection\Tests\Fixtures\FixtureSuit;
use Renesans\Reflection\Tests\Fixtures\PlainFixture;

final class MemoryCacheTest extends TestCase
{
    #[Test]
    public function itCachesMetadataInMemoryAndClearsIt(): void
    {
        $cache = new ReflectionCache();
        self::assertNull($cache->getCacheDir());
        self::assertSame(0, $cache->getMemoryCount());
        self::assertFalse($cache->hasClass(ChildFixture::class));

        $class = $cache->class(ChildFixture::class);
        self::assertSame($class, $cache->class(ChildFixture::class));
        self::assertTrue($cache->hasClass(ChildFixture::class));

        $method = $cache->method(ChildFixture::class, 'interfaceMethod');
        self::assertSame($method, $cache->method(ChildFixture::class, 'INTERFACEMETHOD'));
        $property = $cache->property(PlainFixture::class, 'plain');
        self::assertSame($property, $cache->property(PlainFixture::class, 'PLAIN'));
        $function = $cache->function('renesans_global_fixture_function');
        self::assertSame($function, $cache->function('reneSANS_global_fixture_function'));
        self::assertGreaterThan(0, $cache->getMemoryCount());

        $cache->clear();
        self::assertSame(0, $cache->getMemoryCount());
        self::assertFalse($cache->hasClass(ChildFixture::class));

        $reloaded = $cache->class(ChildFixture::class);
        self::assertNotSame($class, $reloaded);
        self::assertEquals($class, $reloaded);
    }

    #[Test]
    public function itWarmsUpClassesMethodsAndProperties(): void
    {
        $dir = sys_get_temp_dir() . '/renesans-reflection-warmup-' . bin2hex(random_bytes(8));
        try {
            $cache = new ReflectionCache($dir);
            $classes = (static function (): iterable {
                yield ChildFixture::class;
                yield '\\' . FixtureSuit::class;
            })();

            $cache->warmUp($classes);

            self::assertTrue($cache->hasClass(ChildFixture::class));
            self::assertTrue($cache->hasClass(FixtureSuit::class));
            self::assertGreaterThan(0, $cache->getMemoryCount());

            $files = glob($dir . '/renesans_reflection_*.cache');
            self::assertIsArray($files);
            self::assertCount(2, $files);

            $method = $cache->method(ChildFixture::class, 'interfaceMethod');
            self::assertSame($method, $cache->method(ChildFixture::class, 'interfaceMethod'));
            $property = $cache->property(ChildFixture::class, 'parentProp');
            self::assertSame($property, $cache->property(ChildFixture::class, 'parentProp'));
        } finally {
            if (is_dir($dir)) {
                $files = glob($dir . '/*');
                if ($files !== false) {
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

    #[Test]
    public function warmUpThrowsClassNotFoundForUnknownClass(): void
    {
        $cache = new ReflectionCache();

        $this->expectException(ClassNotFoundException::class);
        $cache->warmUp(['Renesans\\Reflection\\Tests\\Fixtures\\MissingClass']);
    }

    #[Test]
    public function itThrowsForEmptyClassName(): void
    {
        $cache = new ReflectionCache();

        $this->expectException(ClassNotFoundException::class);
        $cache->class('\\');
    }
}
