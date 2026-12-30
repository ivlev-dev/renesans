<?php

declare(strict_types=1);

namespace Renesans\Migrations\Tests;

require_once __DIR__ . '/TestCase.php';

use PHPUnit\Framework\Attributes\Test;
use Renesans\Migrations\Exception\MigrationException;
use Renesans\Migrations\MigrationLoader;
use Renesans\Migrations\MigrationLock;
use Renesans\Migrations\Migrator;
use Renesans\Migrations\OrmSchemaDiffer;
use Renesans\Migrations\SchemaWiper;
use Renesans\Migrations\Tests\Fixtures\DiffEntityV1;
use Renesans\Migrations\Tests\Fixtures\SchemaStubConnection;
use Renesans\Migrations\Tests\Fixtures\SpyLock;
use Renesans\Orm\EntityManager;

final class MigrationHardeningTest extends TestCase
{
    #[Test]
    public function freshRefreshAndWipeHoldSingleLockForWholeOperation(): void
    {
        $this->runCoroutine(function (): void {
            $connection = $this->sqliteConnection();
            $directory = $this->tempDirectory();
            $this->writeMigration(
                $directory,
                '001',
                'Create items',
                ['CREATE TABLE lock_items (id INTEGER PRIMARY KEY)'],
                ['DROP TABLE lock_items'],
            );

            $freshLock = new SpyLock();
            $migrator = new Migrator($connection, new MigrationLoader([$directory]), null, $freshLock, 'fresh_key');
            $migrator->fresh();
            self::assertSame(['acquire:fresh_key', 'release:fresh_key'], $freshLock->events);

            $refreshLock = new SpyLock();
            $migrator = new Migrator($connection, new MigrationLoader([$directory]), null, $refreshLock, 'refresh_key');
            $migrator->refresh();
            self::assertSame(['acquire:refresh_key', 'release:refresh_key'], $refreshLock->events);

            $wipeLock = new SpyLock();
            $migrator = new Migrator($connection, new MigrationLoader([$directory]), null, $wipeLock, 'wipe_key');
            $migrator->wipe();
            self::assertSame(['acquire:wipe_key', 'release:wipe_key'], $wipeLock->events);
        });
    }

    #[Test]
    public function loaderRejectsSymlinksAndOversizedFiles(): void
    {
        $directory = $this->tempDirectory();
        $path = $this->writeMigration($directory, '001', 'One', [], []);
        $link = $directory . '/002.php';
        symlink($path, $link);

        try {
            (new MigrationLoader([$directory]))->load();
            self::fail('Expected symlink rejection');
        } catch (MigrationException $error) {
            self::assertStringContainsString('symbolic link', $error->getMessage());
        }

        @unlink($link);
        file_put_contents($directory . '/003.php', str_repeat(' ', 1_048_577));

        try {
            (new MigrationLoader([$directory]))->load();
            self::fail('Expected size rejection');
        } catch (MigrationException $error) {
            self::assertStringContainsString('maximum size', $error->getMessage());
        }
    }

    #[Test]
    public function fileLockUsesRestrictedPermissionsAndTimeout(): void
    {
        $this->runCoroutine(function (): void {
            $connection = $this->sqliteConnection();
            $directory = $this->tempDirectory() . '/locks';
            $lock = new MigrationLock($directory, 0.05);
            $lock->acquire($connection, 'perm-key');

            $file = $directory . '/renesans-migrations-' . sha1('perm-key') . '.lock';
            self::assertSame(0700, fileperms($directory) & 0777);
            self::assertSame(0600, fileperms($file) & 0777);
            $lock->release($connection, 'perm-key');

            $symlinkDir = $this->tempDirectory();
            $target = $symlinkDir . '/target.lock';
            file_put_contents($target, '');
            $linkPath = $symlinkDir . '/renesans-migrations-' . sha1('link-key') . '.lock';
            symlink($target, $linkPath);

            try {
                (new MigrationLock($symlinkDir))->acquire($connection, 'link-key');
                self::fail('Expected lock symlink rejection');
            } catch (MigrationException $error) {
                self::assertStringContainsString('symbolic link', $error->getMessage());
            }
        });
    }

    #[Test]
    public function fileLockTimesOutWhenHeldByAnotherHandle(): void
    {
        $this->runCoroutine(function (): void {
            $connection = $this->sqliteConnection();
            $directory = $this->tempDirectory();
            $first = new MigrationLock($directory, 0.0);
            $first->acquire($connection, 'busy-key');
            $second = new MigrationLock($directory, 0.05);

            try {
                $second->acquire($connection, 'busy-key');
                self::fail('Expected lock timeout');
            } catch (MigrationException $error) {
                self::assertStringContainsString('Unable to acquire migration lock file', $error->getMessage());
            } finally {
                $first->release($connection, 'busy-key');
            }
        });
    }

    #[Test]
    public function differRestoresNullabilityDefaultAndUniqueInDownMigration(): void
    {
        $this->runCoroutine(function (): void {
            $connection = $this->sqliteConnection();
            $connection->execute(
                'CREATE TABLE diff_entities (id INTEGER PRIMARY KEY, name VARCHAR(100) NOT NULL,'
                . " legacy VARCHAR(20) NOT NULL DEFAULT 'x', code VARCHAR(20) UNIQUE)",
            );
            $em = new EntityManager($connection);
            $diff = (new OrmSchemaDiffer($em, [DiffEntityV1::class]))->diff(true);
            $down = implode("\n", $diff['down']);
            self::assertStringContainsString('ADD COLUMN "legacy" VARCHAR(20) NOT NULL DEFAULT \'x\'', $down);
            self::assertStringContainsString('ADD COLUMN "code" VARCHAR(20) UNIQUE', $down);
        });
    }

    #[Test]
    public function mysqlWiperRestoresOriginalForeignKeyChecksValue(): void
    {
        $connection = new SchemaStubConnection('mysql', [
            '@@FOREIGN_KEY_CHECKS' => [['foreign_key_checks' => 0]],
            'information_schema.TABLES' => [['name' => 'items', 'type' => 'BASE TABLE']],
        ]);
        (new SchemaWiper($connection))->wipe();

        $executed = array_column($connection->executed, 'sql');
        self::assertSame(
            ['SET FOREIGN_KEY_CHECKS = 0', 'DROP TABLE IF EXISTS `items`', 'SET FOREIGN_KEY_CHECKS = 0'],
            $executed,
        );
    }
}
