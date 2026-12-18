<?php

declare(strict_types=1);

namespace Renesans\WebDav\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\WebDav\Exceptions\AccessDeniedException;
use Renesans\WebDav\Exceptions\BadRequestException;
use Renesans\WebDav\PathNormalizer;

final class PathNormalizerTest extends TestCase
{
    #[Test]
    public function normalizeHandlesEmptyRootAndRelativePaths(): void
    {
        $this->assertSame('/', PathNormalizer::normalize(''));
        $this->assertSame('/', PathNormalizer::normalize('/'));
        $this->assertSame('/a', PathNormalizer::normalize('a'));
        $this->assertSame('/a/b', PathNormalizer::normalize('/a/b'));
    }

    #[Test]
    public function normalizeRemovesDuplicatesDotsAndTrailingSlash(): void
    {
        $this->assertSame('/a/b/c', PathNormalizer::normalize('/a//b/./c/'));
        $this->assertSame('/a', PathNormalizer::normalize('///a///'));
        $this->assertSame('/a/b', PathNormalizer::normalize('a/./b/.'));
        $this->assertSame('/.hidden/file', PathNormalizer::normalize('/.hidden//file'));
    }

    #[Test]
    public function normalizeRejectsTraversal(): void
    {
        $this->expectException(AccessDeniedException::class);
        PathNormalizer::normalize('/a/../b');
    }

    #[Test]
    public function normalizeRejectsLeadingTraversal(): void
    {
        $this->expectException(AccessDeniedException::class);
        PathNormalizer::normalize('/..');
    }

    #[Test]
    public function normalizeRejectsNullByte(): void
    {
        $this->expectException(BadRequestException::class);
        PathNormalizer::normalize("/a\0b");
    }

    #[Test]
    public function normalizeBasePathHandlesEmptyAndSlash(): void
    {
        $this->assertSame('', PathNormalizer::normalizeBasePath(''));
        $this->assertSame('', PathNormalizer::normalizeBasePath('/'));
        $this->assertSame('', PathNormalizer::normalizeBasePath('   '));
    }

    #[Test]
    public function normalizeBasePathAddsLeadingSlashAndTrimsTrailing(): void
    {
        $this->assertSame('/dav', PathNormalizer::normalizeBasePath('dav'));
        $this->assertSame('/dav', PathNormalizer::normalizeBasePath('/dav/'));
        $this->assertSame('/dav', PathNormalizer::normalizeBasePath(' /dav/ '));
        $this->assertSame('/a/b', PathNormalizer::normalizeBasePath('/a//b/'));
    }

    #[Test]
    public function normalizeBasePathRejectsTraversal(): void
    {
        $this->expectException(AccessDeniedException::class);
        PathNormalizer::normalizeBasePath('/dav/../etc');
    }

    #[Test]
    public function fromUriPathDecodesSegments(): void
    {
        $this->assertSame('/a b', PathNormalizer::fromUriPath('/a%20b'));
        $this->assertSame('/a/b', PathNormalizer::fromUriPath('/a/b/'));
        $this->assertSame('/', PathNormalizer::fromUriPath(''));
        $this->assertSame('/a%2Fb', PathNormalizer::fromUriPath('/a%252Fb'));
    }

    #[Test]
    public function fromUriPathRejectsRelativeUri(): void
    {
        $this->expectException(BadRequestException::class);
        PathNormalizer::fromUriPath('relative/path');
    }

    #[Test]
    public function fromUriPathRejectsEncodedSlash(): void
    {
        $this->expectException(BadRequestException::class);
        PathNormalizer::fromUriPath('/a%2Fb');
    }

    #[Test]
    public function fromUriPathRejectsEncodedNullByte(): void
    {
        $this->expectException(BadRequestException::class);
        PathNormalizer::fromUriPath('/a%00b');
    }

    #[Test]
    public function fromUriPathRejectsTraversal(): void
    {
        $this->expectException(AccessDeniedException::class);
        PathNormalizer::fromUriPath('/a/%2e%2e/b');
    }

    #[Test]
    public function fromUriPathStripsBasePath(): void
    {
        $this->assertSame('/', PathNormalizer::fromUriPath('/dav', '/dav'));
        $this->assertSame('/', PathNormalizer::fromUriPath('/dav/', '/dav/'));
        $this->assertSame('/file.txt', PathNormalizer::fromUriPath('/dav/file.txt', 'dav'));
        $this->assertSame('/a b', PathNormalizer::fromUriPath('/dav/a%20b', '/dav'));
        $this->assertSame('/a', PathNormalizer::fromUriPath('/a', ''));
    }

    #[Test]
    public function fromUriPathRejectsPathOutsideBase(): void
    {
        $this->expectException(BadRequestException::class);
        PathNormalizer::fromUriPath('/other/file', '/dav');
    }

    #[Test]
    public function fromUriPathRejectsPrefixLookalike(): void
    {
        $this->expectException(BadRequestException::class);
        PathNormalizer::fromUriPath('/davish/file', '/dav');
    }

    #[Test]
    public function parentReturnsNullForRootAndCorrectParentOtherwise(): void
    {
        $this->assertNull(PathNormalizer::parent('/'));
        $this->assertNull(PathNormalizer::parent(''));
        $this->assertSame('/', PathNormalizer::parent('/a'));
        $this->assertSame('/a', PathNormalizer::parent('/a/b'));
        $this->assertSame('/a', PathNormalizer::parent('/a/b/'));
    }

    #[Test]
    public function basenameReturnsEmptyForRootAndLastSegmentOtherwise(): void
    {
        $this->assertSame('', PathNormalizer::basename('/'));
        $this->assertSame('', PathNormalizer::basename(''));
        $this->assertSame('a', PathNormalizer::basename('/a'));
        $this->assertSame('b', PathNormalizer::basename('/a/b/'));
    }

    #[Test]
    public function isDescendantDetectsProperDescendants(): void
    {
        $this->assertTrue(PathNormalizer::isDescendant('/a/b', '/a'));
        $this->assertTrue(PathNormalizer::isDescendant('/a/b/c', '/a'));
        $this->assertTrue(PathNormalizer::isDescendant('/a', '/'));
        $this->assertTrue(PathNormalizer::isDescendant('/x', '/'));
        $this->assertFalse(PathNormalizer::isDescendant('/a', '/a'));
        $this->assertFalse(PathNormalizer::isDescendant('/', '/'));
        $this->assertFalse(PathNormalizer::isDescendant('/ab', '/a'));
        $this->assertFalse(PathNormalizer::isDescendant('/a', '/a/b'));
    }

    #[Test]
    public function joinCombinesBaseAndPath(): void
    {
        $this->assertSame('/a', PathNormalizer::join('', '/a'));
        $this->assertSame('/', PathNormalizer::join('', '/'));
        $this->assertSame('/dav/a', PathNormalizer::join('/dav', '/a'));
        $this->assertSame('/dav/a', PathNormalizer::join('/dav/', 'a'));
        $this->assertSame('/dav', PathNormalizer::join('/dav', '/'));
        $this->assertSame('/dav', PathNormalizer::join('/', '/dav'));
        $this->assertSame('/dav', PathNormalizer::join('/dav', ''));
    }

    #[Test]
    public function joinAndFromUriPathFastPathsTreatRootBaseAsEmpty(): void
    {
        $this->assertSame('/a/b', PathNormalizer::join('/', '/a/b'));
        $this->assertSame('/a', PathNormalizer::fromUriPath('/a', '/'));
        $this->assertSame('/', PathNormalizer::fromUriPath('/', '/'));
    }

    #[Test]
    public function normalizeKeepsCleanAbsolutePathWithoutReallocationSemantics(): void
    {
        $path = '/already/normalized.txt';
        $this->assertSame($path, PathNormalizer::normalize($path));
        $this->assertSame($path, PathNormalizer::normalize('/' . ltrim($path, '/')));
    }
}
