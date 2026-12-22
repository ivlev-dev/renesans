<?php

declare(strict_types=1);

namespace Renesans\Filesystem\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Renesans\Filesystem\Exception\InvalidPathException;
use Renesans\Filesystem\PathNormalizer;

final class PathNormalizerTest extends TestCase
{
    public function testNormalizesLeadingSlashesAndSegments(): void
    {
        self::assertSame('a/b/c.txt', PathNormalizer::normalize('/a//b/./c.txt'));
        self::assertSame('a/b', PathNormalizer::normalize('\\a\\b\\'));
        self::assertSame('a/b', PathNormalizer::normalize('a/b/'));
        self::assertSame('', PathNormalizer::normalize('///'));
        self::assertSame('', PathNormalizer::normalize('.'));
        self::assertSame('файл.txt', PathNormalizer::normalize('/файл.txt'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidPaths(): iterable
    {
        yield 'dotdot' => ['../secret'];
        yield 'nested dotdot' => ['a/../../b'];
        yield 'middle dotdot' => ['a/../b'];
        yield 'backslash traversal' => ['..\\secret'];
        yield 'null byte' => ["a\0b"];
        yield 'windows drive' => ['C:\\Windows\\system32'];
        yield 'windows drive slash' => ['C:/Windows/system32'];
    }

    #[DataProvider('invalidPaths')]
    public function testRejectsTraversalAndInvalidPaths(string $path): void
    {
        $this->expectException(InvalidPathException::class);
        PathNormalizer::normalize($path);
    }

    public function testNormalizeFileRejectsEmptyPath(): void
    {
        $this->expectException(InvalidPathException::class);
        PathNormalizer::normalizeFile('/');
    }

    public function testEncodePathEncodesSegments(): void
    {
        self::assertSame('folder/a%20b/%D1%84%D0%B0%D0%B9%D0%BB.txt', PathNormalizer::encodePath('folder/a b/файл.txt'));
    }

    public function testFastPathsPreserveNormalizationSemantics(): void
    {
        self::assertSame('folder/sub/file.txt', PathNormalizer::normalize('folder/sub/file.txt'));
        self::assertSame('.hidden', PathNormalizer::normalize('.hidden'));
        self::assertSame('a..b', PathNormalizer::normalize('a..b'));
        self::assertSame('a/b', PathNormalizer::normalize('a\\b'));
        self::assertSame('a/b', PathNormalizer::normalize('a/./b'));
        self::assertSame('', PathNormalizer::normalize(''));
        self::assertSame('same', PathNormalizer::encodePath('same'));
        self::assertSame('a-b_c.d~e', PathNormalizer::encodePath('a-b_c.d~e'));
        self::assertSame('', PathNormalizer::encodePath(''));
    }

    public function testFastPathRejectsWindowsDriveAndTraversal(): void
    {
        foreach (['C:/secret.txt', 'C:\\secret.txt', 'src/../../secret'] as $path) {
            try {
                PathNormalizer::normalize($path);
                self::fail('Expected InvalidPathException for ' . $path);
            } catch (InvalidPathException) {
                self::addToAssertionCount(1);
            }
        }
    }
}
