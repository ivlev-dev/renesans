<?php

declare(strict_types=1);

namespace Renesans\DevServer\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\DevServer\ChangeCollector;
use Renesans\DevServer\FileChange;
use Renesans\DevServer\FileChangeType;

final class ChangeCollectorTest extends TestCase
{
    #[Test]
    public function itStartsEmpty(): void
    {
        $collector = new ChangeCollector();

        self::assertTrue($collector->isEmpty());
        self::assertSame([], $collector->toList());
        self::assertTrue($collector->toBatch()->isEmpty());
    }

    #[Test]
    public function itKeepsInsertionOrderAndDeduplicatesByPath(): void
    {
        $collector = new ChangeCollector();
        $second = new FileChange('/app/b.php', FileChangeType::Added);
        $collector->merge(new FileChange('/app/a.php', FileChangeType::Modified));
        $collector->merge($second);
        $collector->merge(new FileChange('/app/a.php', FileChangeType::Modified));

        self::assertFalse($collector->isEmpty());
        self::assertSame(
            [
                ['/app/a.php', FileChangeType::Modified, false],
                ['/app/b.php', FileChangeType::Added, false],
            ],
            array_map(
                static fn (FileChange $change): array => [$change->path, $change->type, $change->isDirectory],
                $collector->toList(),
            ),
        );
        self::assertSame(['/app/a.php', '/app/b.php'], $collector->toBatch()->paths());
    }

    #[Test]
    public function itMergesTypesWithDeletedPriority(): void
    {
        $collector = new ChangeCollector();
        $collector->merge(new FileChange('/app/a.php', FileChangeType::Added));
        $collector->merge(new FileChange('/app/a.php', FileChangeType::Modified));
        self::assertSame(FileChangeType::Added, $collector->toList()[0]->type);

        $collector->merge(new FileChange('/app/a.php', FileChangeType::Deleted));
        self::assertSame(FileChangeType::Deleted, $collector->toList()[0]->type);

        $collector->merge(new FileChange('/app/a.php', FileChangeType::Added));
        self::assertSame(FileChangeType::Deleted, $collector->toList()[0]->type);

        $collector->merge(new FileChange('/app/b.php', FileChangeType::Deleted));
        $collector->merge(new FileChange('/app/b.php', FileChangeType::Modified));
        self::assertSame(FileChangeType::Deleted, $collector->toList()[1]->type);
    }

    #[Test]
    public function itKeepsExistingObjectWhenMergingSameType(): void
    {
        $collector = new ChangeCollector();
        $first = new FileChange('/app/a.php', FileChangeType::Modified);
        $collector->merge($first);
        $collector->merge(new FileChange('/app/a.php', FileChangeType::Modified));

        self::assertSame($first, $collector->toList()[0]);
    }

    #[Test]
    public function itReplacesEntryWhenDirectoryFlagChanges(): void
    {
        $collector = new ChangeCollector();
        $collector->merge(new FileChange('/app/entry', FileChangeType::Modified, false));
        $collector->merge(new FileChange('/app/entry', FileChangeType::Added, true));

        $changes = $collector->toList();

        self::assertCount(1, $changes);
        self::assertTrue($changes[0]->isDirectory);
        self::assertSame(FileChangeType::Added, $changes[0]->type);
    }
}
