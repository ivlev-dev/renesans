<?php

declare(strict_types=1);

namespace Renesans\DevServer\Tests;

use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\DevServer\FileChange;
use Renesans\DevServer\FileChangeBatch;
use Renesans\DevServer\FileChangeType;
use Renesans\DevServer\InotifyWatcher;
use Renesans\DevServer\Tests\Support\TempDirectory;

final class InotifyWatcherTest extends TestCase
{
    private TempDirectory $temp;

    protected function setUp(): void
    {
        $this->temp = new TempDirectory('inotify-');
    }

    protected function tearDown(): void
    {
        $this->temp->remove();
    }

    /**
     * @return array<string, FileChange>
     */
    private function byPath(?FileChangeBatch $batch): array
    {
        self::assertNotNull($batch);

        $result = [];

        foreach ($batch->changes as $change) {
            $result[$change->path] = $change;
        }

        return $result;
    }

    #[Test]
    public function itDetectsModificationOfPhpFile(): void
    {
        $file = $this->temp->write('app.php', '<?php');
        $watcher = new InotifyWatcher([$this->temp->path()], [], ['php'], 20);

        try {
            file_put_contents($file, '<?php echo 1;');
            $changes = $this->byPath($watcher->nextBatch(2.0));

            self::assertArrayHasKey($file, $changes);
            self::assertSame(FileChangeType::Modified, $changes[$file]->type);
            self::assertFalse($changes[$file]->isDirectory);
        } finally {
            $watcher->close();
        }
    }

    #[Test]
    public function itDetectsChangesInWatchedSingleFile(): void
    {
        $file = $this->temp->write('bootstrap.php', '<?php');
        $watcher = new InotifyWatcher([$file], [], ['php'], 20);

        try {
            file_put_contents($file, '<?php $x = 1;');
            $changes = $this->byPath($watcher->nextBatch(2.0));

            self::assertArrayHasKey($file, $changes);
            self::assertSame(FileChangeType::Modified, $changes[$file]->type);
        } finally {
            $watcher->close();
        }
    }

    #[Test]
    public function itFiltersByExtensions(): void
    {
        $this->temp->write('a.php', '<?php');
        $watcher = new InotifyWatcher([$this->temp->path()], [], ['php'], 20);

        try {
            $this->temp->write('readme.txt', 'text');
            self::assertNull($watcher->nextBatch(0.12));

            $php = $this->temp->write('new.php', '<?php');
            $changes = $this->byPath($watcher->nextBatch(2.0));

            self::assertArrayHasKey($php, $changes);
            self::assertCount(1, $changes);
        } finally {
            $watcher->close();
        }
    }

    #[Test]
    public function itAllowsAllExtensionsWhenListIsEmpty(): void
    {
        $this->temp->write('base.php', '<?php');
        $watcher = new InotifyWatcher([$this->temp->path()], [], [], 20);

        try {
            $txt = $this->temp->write('notes.txt', 'text');
            $changes = $this->byPath($watcher->nextBatch(2.0));

            self::assertArrayHasKey($txt, $changes);
        } finally {
            $watcher->close();
        }
    }

    #[Test]
    public function itIgnoresPathsBySegmentGlobAndRegex(): void
    {
        $this->temp->mkdir('vendor/pkg');
        $this->temp->mkdir('cache');
        $this->temp->mkdir('src');
        $this->temp->write('src/keep.php', '<?php');
        $watcher = new InotifyWatcher(
            [$this->temp->path()],
            ['vendor', '*.log', '/^cache\//'],
            ['php'],
            20,
        );

        try {
            $this->temp->write('vendor/pkg/a.php', '<?php');
            $this->temp->write('debug.log', 'log');
            $this->temp->write('cache/x.php', '<?php');
            self::assertNull($watcher->nextBatch(0.15));

            $keep = $this->temp->write('src/keep.php', '<?php // changed');
            $changes = $this->byPath($watcher->nextBatch(2.0));

            self::assertArrayHasKey($keep, $changes);
            self::assertCount(1, $changes);
        } finally {
            $watcher->close();
        }
    }

    #[Test]
    public function itWatchesNewSubdirectoryAndFilesInside(): void
    {
        $this->temp->write('root.php', '<?php');
        $watcher = new InotifyWatcher([$this->temp->path()], [], ['php'], 20);

        try {
            $dir = $this->temp->mkdir('newdir');
            $dirBatch = $this->byPath($watcher->nextBatch(2.0));

            self::assertArrayHasKey($dir, $dirBatch);
            self::assertTrue($dirBatch[$dir]->isDirectory);
            self::assertSame(FileChangeType::Added, $dirBatch[$dir]->type);

            usleep(30000);
            $file = $this->temp->write('newdir/created.php', '<?php');
            $fileBatch = $this->byPath($watcher->nextBatch(2.0));

            self::assertArrayHasKey($file, $fileBatch);
            self::assertSame(FileChangeType::Added, $fileBatch[$file]->type);
        } finally {
            $watcher->close();
        }
    }

    #[Test]
    public function itDetectsDeleteAndRename(): void
    {
        $first = $this->temp->write('first.php', '<?php');
        $second = $this->temp->write('second.php', '<?php');
        $watcher = new InotifyWatcher([$this->temp->path()], [], ['php'], 20);

        try {
            unlink($first);
            $deleteChanges = $this->byPath($watcher->nextBatch(2.0));

            self::assertArrayHasKey($first, $deleteChanges);
            self::assertSame(FileChangeType::Deleted, $deleteChanges[$first]->type);

            $renamed = $this->temp->path('renamed.php');
            rename($second, $renamed);
            $renameChanges = $this->byPath($watcher->nextBatch(2.0));

            self::assertArrayHasKey($second, $renameChanges);
            self::assertSame(FileChangeType::Deleted, $renameChanges[$second]->type);
            self::assertArrayHasKey($renamed, $renameChanges);
            self::assertSame(FileChangeType::Added, $renameChanges[$renamed]->type);
        } finally {
            $watcher->close();
        }
    }

    #[Test]
    public function itHandlesRemovedWatchedSubdirectory(): void
    {
        $this->temp->write('root.php', '<?php');
        $watcher = new InotifyWatcher([$this->temp->path()], [], ['php'], 20);

        try {
            $dir = $this->temp->mkdir('tmpdir');
            $this->byPath($watcher->nextBatch(2.0));

            usleep(30000);
            $file = $this->temp->write('tmpdir/a.php', '<?php');
            $this->byPath($watcher->nextBatch(2.0));

            unlink($file);
            rmdir($dir);
            $changes = $this->byPath($watcher->nextBatch(2.0));

            self::assertArrayHasKey($file, $changes);
            self::assertArrayHasKey($dir, $changes);
            self::assertSame(FileChangeType::Deleted, $changes[$dir]->type);

            $root = $this->temp->write('after.php', '<?php');
            $after = $this->byPath($watcher->nextBatch(2.0));
            self::assertArrayHasKey($root, $after);
        } finally {
            $watcher->close();
        }
    }

    #[Test]
    public function itDoesNotIgnoreWatchedRootEvenWhenNameMatchesPattern(): void
    {
        $root = $this->temp->mkdir('vendor');
        $this->temp->write('vendor/app.php', '<?php');
        $watcher = new InotifyWatcher([$root], ['vendor'], ['php'], 20);

        try {
            $file = $this->temp->write('vendor/app.php', '<?php // changed');
            $changes = $this->byPath($watcher->nextBatch(2.0));

            self::assertArrayHasKey($file, $changes);
            self::assertSame(FileChangeType::Modified, $changes[$file]->type);
        } finally {
            $watcher->close();
        }
    }

    #[Test]
    public function itSkipsIgnoredDirectoriesCreatedAfterStart(): void
    {
        $this->temp->write('root.php', '<?php');
        $watcher = new InotifyWatcher([$this->temp->path()], ['vendor'], ['php'], 20);

        try {
            $this->temp->mkdir('vendor');
            $this->temp->write('vendor/ignored.php', '<?php');
            self::assertNull($watcher->nextBatch(0.12));

            $file = $this->temp->write('kept.php', '<?php');
            $changes = $this->byPath($watcher->nextBatch(2.0));

            self::assertArrayHasKey($file, $changes);
            self::assertArrayNotHasKey($this->temp->path('vendor/ignored.php'), $changes);
            self::assertCount(1, $changes);
        } finally {
            $watcher->close();
        }
    }

    #[Test]
    public function itWatchesDeeplyNestedNewSubdirectories(): void
    {
        $this->temp->write('root.php', '<?php');
        $watcher = new InotifyWatcher([$this->temp->path()], [], ['php'], 20);

        try {
            $this->temp->mkdir('nested/sub/deep');
            $dirBatch = $this->byPath($watcher->nextBatch(2.0));

            self::assertArrayHasKey($this->temp->path('nested'), $dirBatch);
            self::assertTrue($dirBatch[$this->temp->path('nested')]->isDirectory);

            $file = $this->temp->write('nested/sub/deep/created.php', '<?php');
            $fileBatch = $this->byPath($watcher->nextBatch(2.0));

            self::assertArrayHasKey($file, $fileBatch);
            self::assertSame(FileChangeType::Added, $fileBatch[$file]->type);
        } finally {
            $watcher->close();
        }
    }

    #[Test]
    public function itDebouncesRapidWritesIntoOneBatch(): void
    {
        $file = $this->temp->write('rapid.php', '<?php');
        $watcher = new InotifyWatcher([$this->temp->path()], [], ['php'], 80);

        try {
            $started = microtime(true);

            for ($i = 0; $i < 5; $i++) {
                file_put_contents($file, '<?php ' . $i);
                usleep(5000);
            }

            $batch = $watcher->nextBatch(2.0);
            $elapsed = microtime(true) - $started;

            self::assertNotNull($batch);
            self::assertCount(1, $batch->changes);
            self::assertSame($file, $batch->changes[0]->path);
            self::assertGreaterThanOrEqual(0.05, $elapsed);
        } finally {
            $watcher->close();
        }
    }

    #[Test]
    public function itCombinesChangesInDifferentFilesIntoOneBatch(): void
    {
        $first = $this->temp->write('one.php', '<?php');
        $second = $this->temp->write('two.php', '<?php');
        $watcher = new InotifyWatcher([$this->temp->path()], [], ['php'], 60);

        try {
            file_put_contents($first, '<?php 1');
            file_put_contents($second, '<?php 2');

            $batch = $watcher->nextBatch(2.0);
            $changes = $this->byPath($batch);

            self::assertArrayHasKey($first, $changes);
            self::assertArrayHasKey($second, $changes);
            self::assertCount(2, $changes);
        } finally {
            $watcher->close();
        }
    }

    #[Test]
    public function itReturnsNullWhenNoChangesWithinTimeout(): void
    {
        $this->temp->write('idle.php', '<?php');
        $watcher = new InotifyWatcher([$this->temp->path()], [], ['php'], 20);

        try {
            $started = microtime(true);
            $batch = $watcher->nextBatch(0.1);
            $elapsed = microtime(true) - $started;

            self::assertNull($batch);
            self::assertGreaterThanOrEqual(0.08, $elapsed);
        } finally {
            $watcher->close();
        }
    }

    #[Test]
    public function itDoesNotLoopOnSymlinkCycles(): void
    {
        $this->temp->write('root.php', '<?php');
        $link = $this->temp->path('loop');

        if (!@symlink($this->temp->path(), $link)) {
            self::markTestSkipped('Symlinks are not supported in this environment');
        }

        $watcher = new InotifyWatcher([$this->temp->path()], [], ['php'], 20);

        try {
            $file = $this->temp->write('root.php', '<?php // changed');
            $changes = $this->byPath($watcher->nextBatch(2.0));
            self::assertArrayHasKey($file, $changes);
        } finally {
            $watcher->close();
        }
    }

    #[Test]
    public function itNormalizesRelativePathsAndRoots(): void
    {
        $this->temp->write('file.php', '<?php');
        $relative = basename($this->temp->path());

        self::assertDirectoryIsWritable(sys_get_temp_dir());
        $previous = getcwd();
        chdir(dirname($this->temp->path()));

        try {
            $watcher = new InotifyWatcher([$relative], [], ['php'], 20);

            try {
                file_put_contents($this->temp->path('file.php'), '<?php // changed');
                $batch = $watcher->nextBatch(2.0);
                self::assertNotNull($batch);
                self::assertSame(
                    realpath($this->temp->path('file.php')),
                    $batch->changes[0]->path,
                );
            } finally {
                $watcher->close();
            }
        } finally {
            if (is_string($previous)) {
                chdir($previous);
            }
        }
    }

    #[Test]
    public function itThrowsOnMissingWatchPath(): void
    {
        $missing = $this->temp->path('does-not-exist');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Watch path does not exist');

        new InotifyWatcher([$missing]);
    }

    #[Test]
    public function itThrowsOnEmptyPaths(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('At least one watch path is required');

        new InotifyWatcher([]);
    }

    #[Test]
    public function itThrowsOnInvalidIgnoreRegex(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid ignore regex');

        new InotifyWatcher([$this->temp->path()], ['/[/']);
    }

    #[Test]
    public function itThrowsOnNegativeDebounce(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('debounceMs');

        new InotifyWatcher([$this->temp->path()], [], ['php'], -1);
    }

    #[Test]
    public function itRejectsNextBatchAfterClose(): void
    {
        $this->temp->write('a.php', '<?php');
        $watcher = new InotifyWatcher([$this->temp->path()]);
        $watcher->close();
        $watcher->close();

        $this->expectException(LogicException::class);
        $watcher->nextBatch(0.01);
    }

    #[Test]
    public function itClosesInDestructor(): void
    {
        $this->temp->write('a.php', '<?php');
        $watcher = new InotifyWatcher([$this->temp->path()]);
        unset($watcher);

        self::addToAssertionCount(1);
    }

    #[Test]
    public function fileChangeValueObjectExposesData(): void
    {
        $change = new FileChange('/tmp/a.php', FileChangeType::Modified);
        self::assertSame('/tmp/a.php', $change->path);
        self::assertSame(FileChangeType::Modified, $change->type);
        self::assertFalse($change->isDirectory);
    }

    #[Test]
    public function batchHelpersWork(): void
    {
        $empty = new FileChangeBatch([]);
        self::assertTrue($empty->isEmpty());
        self::assertSame(0, $empty->count());
        self::assertSame([], $empty->paths());

        $filled = new FileChangeBatch([
            new FileChange('/tmp/a.php', FileChangeType::Added),
            new FileChange('/tmp/b.php', FileChangeType::Deleted),
        ]);
        self::assertFalse($filled->isEmpty());
        self::assertSame(2, $filled->count());
        self::assertSame(['/tmp/a.php', '/tmp/b.php'], $filled->paths());
    }
}
