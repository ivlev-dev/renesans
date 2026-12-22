<?php

declare(strict_types=1);

namespace Renesans\Migrations\Tests;

require_once __DIR__ . '/TestCase.php';

use PHPUnit\Framework\Attributes\Test;
use Renesans\Migrations\AbstractMigration;
use Renesans\Migrations\Exception\MigrationException;
use Renesans\Migrations\MigrationLoader;
use Renesans\Migrations\Tests\Fixtures\ClassStringMigration;

final class MigrationLoaderTest extends TestCase
{
    #[Test]
    public function itLoadsPathsSortedAndSupportsObjectsAndClassStrings(): void
    {
        $directory = $this->tempDirectory();
        $this->writeMigration($directory, '20240101000002_second', 'Second', ['SELECT 2'], ['SELECT 2']);
        $this->writeMigration($directory, '20240101000001_first', 'First', ['SELECT 1'], ['SELECT 1']);
        file_put_contents(
            $directory . '/20240101000003_class.php',
            "<?php\n\ndeclare(strict_types=1);\n\nreturn " . var_export(ClassStringMigration::class, true) . ";\n",
        );
        file_put_contents($directory . '/ignored.txt', 'not a migration');

        $migrations = (new MigrationLoader([$directory]))->load();
        self::assertSame(
            ['20240101000001_first', '20240101000002_second', '20240101000003_class'],
            array_keys($migrations),
        );
        self::assertInstanceOf(ClassStringMigration::class, $migrations['20240101000003_class']);
        $first = $migrations['20240101000001_first'];
        self::assertInstanceOf(AbstractMigration::class, $first);
        self::assertSame('First', $first->getDescription());
    }

    #[Test]
    public function itLoadsExplicitFileAndEmptyPaths(): void
    {
        $directory = $this->tempDirectory();
        $file = $this->writeMigration($directory, '001_single', 'Single', ['SELECT 1'], ['SELECT 1']);
        $migrations = (new MigrationLoader([$file]))->load();
        self::assertArrayHasKey('001_single', $migrations);
        self::assertSame([], (new MigrationLoader())->load());
    }

    #[Test]
    public function itRejectsMissingPath(): void
    {
        $this->expectException(MigrationException::class);
        new MigrationLoader([sys_get_temp_dir() . '/renesans-missing-' . bin2hex(random_bytes(8))]);
    }

    #[Test]
    public function itRejectsInvalidPathEntry(): void
    {
        $this->expectException(MigrationException::class);
        new MigrationLoader(['']);
    }

    #[Test]
    public function itRejectsFileNotReturningMigration(): void
    {
        $directory = $this->tempDirectory();
        file_put_contents($directory . '/001_bad.php', "<?php\n\ndeclare(strict_types=1);\n\nreturn 123;\n");
        $this->expectException(MigrationException::class);
        (new MigrationLoader([$directory]))->load();
    }

    #[Test]
    public function itRejectsUnknownClassString(): void
    {
        $directory = $this->tempDirectory();
        file_put_contents($directory . '/001_bad.php', "<?php\n\ndeclare(strict_types=1);\n\nreturn 'No\\\\Such\\\\Migration';\n");
        $this->expectException(MigrationException::class);
        (new MigrationLoader([$directory]))->load();
    }

    #[Test]
    public function itRejectsInvalidVersionFileName(): void
    {
        $directory = $this->tempDirectory();
        $this->writeMigration($directory, '_invalid', 'Invalid', [], []);
        $this->expectException(MigrationException::class);
        (new MigrationLoader([$directory]))->load();
    }

    #[Test]
    public function itRejectsDuplicateVersion(): void
    {
        $first = $this->tempDirectory();
        $second = $this->tempDirectory();
        $this->writeMigration($first, '001_dup', 'One', [], []);
        $this->writeMigration($second, '001_dup', 'Two', [], []);
        $this->expectException(MigrationException::class);
        (new MigrationLoader([$first, $second]))->load();
    }

    #[Test]
    public function itRejectsFailingSqlWhenExecuted(): void
    {
        $migration = new class () extends \Renesans\Migrations\AbstractMigration {
            public function upSql(): array
            {
                return [''];
            }
        };

        $connection = $this->sqliteConnection();
        $this->expectException(MigrationException::class);
        $this->runCoroutine(static function () use ($migration, $connection): void {
            $migration->up($connection);
        });
    }
}
