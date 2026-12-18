<?php

declare(strict_types=1);

namespace Renesans\DevServer\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\DevServer\PathFilter;

final class PathFilterTest extends TestCase
{
    #[Test]
    public function itNeverIgnoresRootPaths(): void
    {
        $filter = new PathFilter(['/app/vendor', '/app'], ['vendor', '*.php']);

        self::assertFalse($filter->isIgnored('/app/vendor'));
        self::assertFalse($filter->isIgnored('/app'));
        self::assertTrue($filter->isIgnored('/app/vendor/file.php'));
    }

    #[Test]
    public function itMatchesPlainSegmentsExactlyAndPathPrefixes(): void
    {
        $filter = new PathFilter(
            ['/app'],
            ['vendor', 'src/generated', 'logs'],
        );

        self::assertTrue($filter->isIgnored('/app/vendor/a.php'));
        self::assertTrue($filter->isIgnored('/app/src/vendor/a.php'));
        self::assertFalse($filter->isIgnored('/app/myvendor/a.php'));
        self::assertFalse($filter->isIgnored('/app/vendor2/a.php'));
        self::assertTrue($filter->isIgnored('/app/src/generated/a.php'));
        self::assertTrue($filter->isIgnored('/app/src/generated/deep/a.php'));
        self::assertFalse($filter->isIgnored('/app/src/generated2/a.php'));
        self::assertFalse($filter->isIgnored('/app/other/src/generated/a.php'));
        self::assertTrue($filter->isIgnored('/app/logs/a.php'));
        self::assertFalse($filter->isIgnored('/app/mylogs/a.php'));
    }

    #[Test]
    public function itMatchesGlobPatternsWithSegmentsRangesAndNegation(): void
    {
        $filter = new PathFilter(
            ['/app'],
            ['*.log', 'src/tmp*', '[ab].txt', '[!a]?.tmp', '[', 'foo[[]'],
        );

        self::assertTrue($filter->isIgnored('/app/debug.log'));
        self::assertTrue($filter->isIgnored('/app/nested/debug.log'));
        self::assertTrue($filter->isIgnored('/app/src/tmpbuild/a.php'));
        self::assertFalse($filter->isIgnored('/app/other/src/tmpbuild/a.php'));
        self::assertTrue($filter->isIgnored('/app/a.txt'));
        self::assertTrue($filter->isIgnored('/app/b.txt'));
        self::assertFalse($filter->isIgnored('/app/c.txt'));
        self::assertTrue($filter->isIgnored('/app/b1.tmp'));
        self::assertFalse($filter->isIgnored('/app/a1.tmp'));
        self::assertTrue($filter->isIgnored('/app/[/file.php'));
        self::assertTrue($filter->isIgnored('/app/foo[/file.php'));
        self::assertFalse($filter->isIgnored('/app/normal.php'));
    }

    #[Test]
    public function itMatchesRegexPatternsAgainstRelativePaths(): void
    {
        $filter = new PathFilter(
            ['/app'],
            ['/^cache\//', '/\.tmp$/', '/xx~/'],
        );

        self::assertTrue($filter->isIgnored('/app/cache/item.php'));
        self::assertFalse($filter->isIgnored('/app/src/cache/item.php'));
        self::assertTrue($filter->isIgnored('/app/src/file.tmp'));
        self::assertFalse($filter->isIgnored('/app/src/file.php'));
        self::assertTrue($filter->isIgnored('/app/xx~/file.php'));
    }

    #[Test]
    public function itNormalizesBackslashesAndLongestRoot(): void
    {
        $filter = new PathFilter(['/app', '/app/packages'], ['vendor', '*.log']);

        self::assertTrue($filter->isIgnored('/app/packages/vendor/a.php'));
        self::assertTrue($filter->isIgnored('/app/packages/debug.log'));
        self::assertTrue($filter->isIgnored('/app/other/vendor/a.php'));
        self::assertFalse($filter->isIgnored('/app/packages/src/a.php'));
        self::assertFalse($filter->isIgnored('/outside/vendor/file.php'));
        self::assertTrue($filter->isIgnored('/outside/file.log'));
        self::assertFalse($filter->isIgnored('/outside/file.php'));
    }

    #[Test]
    public function itChecksExtensionsByLastDotAfterSlash(): void
    {
        $filter = new PathFilter(['/app'], [], ['.PHP', 'json']);

        self::assertTrue($filter->extensionAllowed('/app/a.php'));
        self::assertTrue($filter->extensionAllowed('/app/a.PHP'));
        self::assertTrue($filter->extensionAllowed('/app/a.json'));
        self::assertTrue($filter->extensionAllowed('/app/.php'));
        self::assertFalse($filter->extensionAllowed('/app/a.txt'));
        self::assertFalse($filter->extensionAllowed('/app/dir.php/file'));
        self::assertFalse($filter->extensionAllowed('/app/file.'));
        self::assertFalse($filter->extensionAllowed('/app/file'));

        $all = new PathFilter(['/app']);

        self::assertTrue($all->extensionAllowed('/app/file'));
    }

    #[Test]
    public function itProducesStableResultsOnRepeatedAndNormalizedCalls(): void
    {
        $filter = new PathFilter(['/app'], ['vendor', '*.log']);

        for ($i = 0; $i < 10; $i++) {
            self::assertTrue($filter->isIgnored('/app/vendor/a.php'));
            self::assertFalse($filter->isIgnored('/app/src/a.php'));
        }

        self::assertTrue($filter->isIgnored('/app\\vendor\\a.php'));
        self::assertFalse($filter->isIgnored('/app/extra/vendorish/a.php'));
    }

    #[Test]
    public function itDoesNotLetSegmentGlobsCrossDirectoryBoundaries(): void
    {
        $filter = new PathFilter(['/app'], ['foo*bar', 'a?c', '*.log']);

        self::assertFalse($filter->isIgnored('/app/foo/x/bar/file.php'));
        self::assertTrue($filter->isIgnored('/app/fooxbar/file.php'));
        self::assertFalse($filter->isIgnored('/app/a/c/file.php'));
        self::assertTrue($filter->isIgnored('/app/abc/file.php'));
        self::assertTrue($filter->isIgnored('/app/nested/debug.log'));
        self::assertTrue($filter->isIgnored('/app/debug.log/inner.php'));
        self::assertFalse($filter->isIgnored('/app/nested/debug.log.txt'));
    }

    #[Test]
    public function itCachesExtensionChecksConsistently(): void
    {
        $filter = new PathFilter(['/app'], [], ['php', 'json']);

        for ($i = 0; $i < 5; $i++) {
            self::assertTrue($filter->extensionAllowed('/app/a.php'));
            self::assertFalse($filter->extensionAllowed('/app/a.txt'));
            self::assertFalse($filter->extensionAllowed('/app/dir.php/file'));
        }

        $empty = new PathFilter(['/app'], [], []);

        self::assertTrue($empty->extensionAllowed('/app/anything'));
    }

    #[Test]
    public function itUsesLongestRootPrefixLengthWhenMatching(): void
    {
        $filter = new PathFilter(['/app/', '/app/packages/'], ['vendor', '*.log']);

        self::assertTrue($filter->isIgnored('/app/packages/vendor/a.php'));
        self::assertTrue($filter->isIgnored('/app/vendor/a.php'));
        self::assertFalse($filter->isIgnored('/app/packages/src/a.php'));
        self::assertTrue($filter->isIgnored('/app/packages/src/debug.log'));
    }

    #[Test]
    public function itRejectsInvalidPatternsAndExtensions(): void
    {
        try {
            new PathFilter(['/app'], ['']);
            self::fail('Expected invalid empty pattern exception');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('Ignore patterns must be non-empty', $exception->getMessage());
        }

        try {
            new PathFilter(['/app'], ['/[/']);
            self::fail('Expected invalid regex exception');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('Invalid ignore regex pattern', $exception->getMessage());
        }

        try {
            new PathFilter(['/app'], ['/']);
            self::fail('Expected invalid pattern exception');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('Invalid ignore pattern', $exception->getMessage());
        }

        try {
            new PathFilter(['/app'], [], ['.']);
            self::fail('Expected invalid extension exception');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('Extensions must be non-empty', $exception->getMessage());
        }
    }
}
