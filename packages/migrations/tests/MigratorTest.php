<?php

declare(strict_types=1);

namespace Renesans\Migrations\Tests;

require_once __DIR__ . '/TestCase.php';

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Renesans\Database\ConnectionInterface;
use Renesans\Migrations\Exception\MigrationException;
use Renesans\Migrations\MigrationLoader;
use Renesans\Migrations\MigrationRepository;
use Renesans\Migrations\Migrator;
use Renesans\Migrations\Tests\Fixtures\CustomMigration;
use Renesans\Migrations\Tests\Fixtures\SpyLock;

final class MigratorTest extends TestCase
{
    #[Test]
    public function itMigratesRollsBackAndReportsStatus(): void
    {
        $this->runCoroutine(function (): void {
            $connection = $this->sqliteConnection();
            $directory = $this->tempDirectory();
            $this->writeMigration(
                $directory,
                '001',
                'Create items',
                ['CREATE TABLE items (id INTEGER PRIMARY KEY, name VARCHAR(100) NOT NULL)'],
                ['DROP TABLE items'],
            );
            $this->writeMigration(
                $directory,
                '002',
                'Seed item',
                ["INSERT INTO items (id, name) VALUES (1, 'first')"],
                ['DELETE FROM items WHERE id = 1'],
            );

            $lock = new SpyLock();
            $migrator = new Migrator($connection, new MigrationLoader([$directory]), null, $lock, 'test_key');
            self::assertInstanceOf(MigrationLoader::class, $migrator->getLoader());
            self::assertInstanceOf(MigrationRepository::class, $migrator->getRepository());

            self::assertSame(['001', '002'], $migrator->pending());
            $status = $migrator->status();
            self::assertSame('pending', $status[0]['status']);
            self::assertSame('Create items', $status[0]['name']);
            self::assertNull($status[0]['batch']);

            $dryRun = $migrator->migrate(null, true);
            self::assertCount(2, $dryRun);
            self::assertSame('dry-run', $dryRun[0]['status']);
            self::assertSame(['CREATE TABLE items (id INTEGER PRIMARY KEY, name VARCHAR(100) NOT NULL)'], $dryRun[0]['sql']);
            self::assertFalse($migrator->getRepository()->exists());
            self::assertSame([], $lock->events);
            self::assertSame(['001', '002'], $migrator->pending());

            $migrated = $migrator->migrate();
            self::assertCount(2, $migrated);
            self::assertSame('migrated', $migrated[0]['status']);
            self::assertSame('001', $migrated[0]['version']);
            self::assertSame('Create items', $migrated[0]['name']);
            self::assertNull($migrated[0]['sql']);
            self::assertGreaterThanOrEqual(0, $migrated[0]['executionMs']);
            self::assertSame(['acquire:test_key', 'release:test_key'], $lock->events);
            self::assertSame([], $migrator->pending());
            self::assertTrue($migrator->getRepository()->exists());
            self::assertSame(1, $migrator->getRepository()->getLastBatch());
            self::assertSame('first', $connection->query('SELECT name FROM items WHERE id = 1')->scalar());

            $applied = $migrator->status();
            self::assertSame('applied', $applied[0]['status']);
            self::assertSame(1, $applied[0]['batch']);
            self::assertNotNull($applied[0]['appliedAt']);

            self::assertSame([], $migrator->migrate());
            self::assertSame('first', $connection->query('SELECT name FROM items WHERE id = 1')->scalar());

            $rollbackDryRun = $migrator->rollback(null, true);
            self::assertCount(2, $rollbackDryRun);
            self::assertSame('002', $rollbackDryRun[0]['version']);
            self::assertSame('dry-run', $rollbackDryRun[0]['status']);
            self::assertSame(['DELETE FROM items WHERE id = 1'], $rollbackDryRun[0]['sql']);
            self::assertCount(2, $migrator->getRepository()->getRan());

            $rolledBack = $migrator->rollback();
            self::assertCount(2, $rolledBack);
            self::assertSame('002', $rolledBack[0]['version']);
            self::assertSame('rolled-back', $rolledBack[0]['status']);
            self::assertSame('001', $rolledBack[1]['version']);
            self::assertSame([], $migrator->getRepository()->getRan());
            self::assertNull($connection->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'items'")->scalar());
            self::assertSame([], $migrator->rollback());
            self::assertSame([
                'acquire:test_key',
                'release:test_key',
                'acquire:test_key',
                'release:test_key',
            ], $lock->events);
        });
    }

    #[Test]
    public function itSupportsLimitBatchesAndStepsRollback(): void
    {
        $this->runCoroutine(function (): void {
            $connection = $this->sqliteConnection();
            $directory = $this->tempDirectory();
            $this->writeMigration($directory, '001', 'Create', ['CREATE TABLE t (id INTEGER PRIMARY KEY)'], ['DROP TABLE t']);
            $this->writeMigration($directory, '002', 'Insert 1', ['INSERT INTO t (id) VALUES (1)'], ['DELETE FROM t WHERE id = 1']);
            $this->writeMigration($directory, '003', 'Insert 2', ['INSERT INTO t (id) VALUES (2)'], ['DELETE FROM t WHERE id = 2']);

            $migrator = new Migrator($connection, new MigrationLoader([$directory]), null, new SpyLock(), 'k');

            $first = $migrator->migrate(1);
            self::assertSame(['001'], array_column($first, 'version'));
            self::assertSame(1, $migrator->getRepository()->getLastBatch());

            $second = $migrator->migrate(1);
            self::assertSame(['002'], array_column($second, 'version'));
            self::assertSame(2, $migrator->getRepository()->getLastBatch());

            $third = $migrator->migrate(0);
            self::assertSame(['003'], array_column($third, 'version'));
            self::assertSame(3, $migrator->getRepository()->getLastBatch());

            $steps = $migrator->rollback(1);
            self::assertSame(['003'], array_column($steps, 'version'));
            self::assertSame(['001', '002'], $migrator->getRepository()->loggedVersions());

            $steps = $migrator->rollback(5);
            self::assertSame(['002', '001'], array_column($steps, 'version'));
            self::assertSame([], $migrator->getRepository()->getRan());
            self::assertSame([], $migrator->rollback(1));
        });
    }

    #[Test]
    public function itRollsBackFailedMigrationAndReleasesLock(): void
    {
        $this->runCoroutine(function (): void {
            $connection = $this->sqliteConnection();
            $directory = $this->tempDirectory();
            $this->writeMigration($directory, '001', 'Good', ['CREATE TABLE good (id INTEGER PRIMARY KEY)'], ['DROP TABLE good']);
            $this->writeMigration(
                $directory,
                '002',
                'Bad',
                ['CREATE TABLE should_rollback (id INTEGER)', 'INSERT INTO missing_table (id) VALUES (1)'],
                [],
            );

            $lock = new SpyLock();
            $migrator = new Migrator($connection, new MigrationLoader([$directory]), null, $lock, 'failure_key');

            try {
                $migrator->migrate();
                self::fail('Expected migration failure');
            } catch (MigrationException $error) {
                self::assertStringContainsString('002', $error->getMessage());
                self::assertStringContainsString('missing_table', $error->getMessage());
                self::assertNotNull($error->getPrevious());
            }

            self::assertSame(['001'], $migrator->getRepository()->loggedVersions());
            self::assertNotNull($connection->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'good'")->scalar());
            self::assertNull($connection->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'should_rollback'")->scalar());
            self::assertSame(['acquire:failure_key', 'release:failure_key'], $lock->events);
        });
    }

    #[Test]
    public function itRollsBackFailedRollbackTransaction(): void
    {
        $this->runCoroutine(function (): void {
            $connection = $this->sqliteConnection();
            $directory = $this->tempDirectory();
            $this->writeMigration(
                $directory,
                '001',
                'Broken down',
                ['CREATE TABLE rollback_items (id INTEGER PRIMARY KEY)'],
                ['CREATE TABLE should_rollback_down (id INTEGER)', 'DROP TABLE missing_table'],
            );

            $migrator = new Migrator($connection, new MigrationLoader([$directory]), null, new SpyLock(), 'k');
            $migrator->migrate();

            try {
                $migrator->rollback();
                self::fail('Expected rollback failure');
            } catch (MigrationException $error) {
                self::assertStringContainsString('001', $error->getMessage());
            }

            self::assertSame(['001'], $migrator->getRepository()->loggedVersions());
            self::assertNull($connection->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'should_rollback_down'")->scalar());
            self::assertNotNull($connection->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'rollback_items'")->scalar());
        });
    }

    #[Test]
    public function itReportsPendingAppliedAndMissingMigrations(): void
    {
        $this->runCoroutine(function (): void {
            $connection = $this->sqliteConnection();
            $directory = $this->tempDirectory();
            $this->writeMigration($directory, '001', 'One', ['CREATE TABLE status_t (id INTEGER)'], ['DROP TABLE status_t']);
            $this->writeMigration($directory, '003', 'Three', ['DROP TABLE status_t'], []);

            $migrator = new Migrator($connection, new MigrationLoader([$directory]), null, new SpyLock(), 'k');
            $repository = $migrator->getRepository();
            $repository->ensureTable();
            $repository->log('001', 'One', 1, 2, '2024-01-01 00:00:00');
            $repository->log('002', 'Missing', 1, 3, '2024-01-01 00:00:01');

            $status = $migrator->status();
            self::assertSame(['001', '002', '003'], array_column($status, 'version'));
            self::assertSame(['applied', 'missing', 'pending'], array_column($status, 'status'));
            self::assertSame(1, $status[0]['batch']);
            self::assertSame('2024-01-01 00:00:00', $status[0]['appliedAt']);
            self::assertSame(2, $status[0]['executionMs']);
            self::assertSame('Missing', $status[1]['name']);
            self::assertSame('Three', $status[2]['name']);
            self::assertNull($status[2]['batch']);
        });
    }

    #[Test]
    public function itRejectsRollbackWhenMigrationFileIsMissing(): void
    {
        $this->runCoroutine(function (): void {
            $connection = $this->sqliteConnection();
            $directory = $this->tempDirectory();
            $empty = $this->tempDirectory();
            $this->writeMigration($directory, '001', 'One', ['CREATE TABLE m (id INTEGER)'], ['DROP TABLE m']);
            $migrator = new Migrator($connection, new MigrationLoader([$directory]), null, new SpyLock(), 'k');
            $migrator->migrate();

            $broken = new Migrator($connection, new MigrationLoader([$empty]), null, new SpyLock(), 'k');
            $this->expectException(MigrationException::class);
            $broken->rollback();
        });
    }

    #[Test]
    public function itDoesNotMutateDatabaseOnDryRunWithoutJournalTable(): void
    {
        $this->runCoroutine(function (): void {
            $connection = $this->sqliteConnection();
            $directory = $this->tempDirectory();
            $this->writeMigration($directory, '001', 'One', ['CREATE TABLE dry_items (id INTEGER)'], ['DROP TABLE dry_items']);
            $migrator = new Migrator($connection, new MigrationLoader([$directory]), null, new SpyLock(), 'dry_key');

            $records = $migrator->migrate(null, true);
            self::assertSame('dry-run', $records[0]['status']);
            self::assertFalse($migrator->getRepository()->exists());
            self::assertNull($connection->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'dry_items'")->scalar());
            self::assertSame([], $migrator->rollback(null, true));
        });
    }

    #[Test]
    public function itRejectsDryRunForCustomMigration(): void
    {
        $this->runCoroutine(function (): void {
            $connection = $this->sqliteConnection();
            $directory = $this->tempDirectory();
            file_put_contents(
                $directory . '/001_custom.php',
                "<?php\n\ndeclare(strict_types=1);\n\nreturn " . var_export(CustomMigration::class, true) . ";\n",
            );
            $migrator = new Migrator($connection, new MigrationLoader([$directory]), null, new SpyLock(), 'k');
            $this->expectException(MigrationException::class);
            $migrator->migrate(null, true);
        });
    }

    #[Test]
    public function itRejectsNegativeLimitAndSteps(): void
    {
        $this->runCoroutine(function (): void {
            $connection = $this->sqliteConnection();
            $migrator = new Migrator($connection, new MigrationLoader([]), null, new SpyLock(), 'k');

            try {
                $migrator->migrate(-1);
                self::fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
            }

            $this->expectException(InvalidArgumentException::class);
            $migrator->rollback(-1);
        });
    }

    #[Test]
    public function itMigratesAndRollsBackOnPostgres(): void
    {
        $this->exerciseDriver('pgsql');
    }

    #[Test]
    public function itMigratesAndRollsBackOnMysql(): void
    {
        $this->exerciseDriver('mysql');
    }

    private function exerciseDriver(string $driver): void
    {
        $suffix = bin2hex(random_bytes(4));
        $table = 'mig_items_' . $suffix;
        $journal = 'mig_journal_' . $suffix;
        $failTable = 'mig_fail_' . $suffix;
        $driverName = $driver;

        $this->runCoroutine(function () use ($driverName, $table, $journal, $failTable, $suffix): void {
            $connection = $this->connectionForDriver($driverName);
            $quote = $driverName === 'mysql' ? '`' : '"';
            $directory = $this->tempDirectory();
            $this->writeMigration(
                $directory,
                '001',
                'Create items',
                ['CREATE TABLE ' . $quote . $table . $quote . ' (id INTEGER PRIMARY KEY, name VARCHAR(50))'],
                ['DROP TABLE ' . $quote . $table . $quote],
            );
            $this->writeMigration(
                $directory,
                '002',
                'Insert item',
                ["INSERT INTO " . $quote . $table . $quote . " (id, name) VALUES (1, 'one')"],
                ["DELETE FROM " . $quote . $table . $quote . ' WHERE id = 1'],
            );

            $migrator = new Migrator(
                $connection,
                new MigrationLoader([$directory]),
                new MigrationRepository($connection, $journal),
                new \Renesans\Migrations\MigrationLock(),
                'mig_lock_' . $suffix,
            );

            try {
                $records = $migrator->migrate();
                self::assertCount(2, $records);
                self::assertSame('one', $connection->query('SELECT name FROM ' . $quote . $table . $quote . ' WHERE id = 1')->scalar());
                self::assertSame(['001', '002'], $migrator->getRepository()->loggedVersions());

                $rolledBack = $migrator->rollback();
                self::assertSame(['002', '001'], array_column($rolledBack, 'version'));
                self::assertSame([], $migrator->getRepository()->loggedVersions());
                self::assertNull($connection->query(
                    'SELECT 1 FROM ' . ($driverName === 'mysql' ? 'information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?' : 'information_schema.tables WHERE table_schema = current_schema() AND table_name = ?'),
                    [$table],
                )->scalar());
            } finally {
                $connection->execute('DROP TABLE IF EXISTS ' . $quote . $table . $quote);
                $connection->execute('DROP TABLE IF EXISTS ' . $quote . $journal . $quote);

                $failDirectory = $this->tempDirectory();
                $this->writeMigration(
                    $failDirectory,
                    '001',
                    'Failing',
                    [
                        'CREATE TABLE ' . $quote . $failTable . $quote . ' (id INTEGER)',
                        'INSERT INTO missing_table_' . $suffix . ' (id) VALUES (1)',
                    ],
                    [],
                );
                $failMigrator = new Migrator(
                    $connection,
                    new MigrationLoader([$failDirectory]),
                    new MigrationRepository($connection, $journal),
                    new \Renesans\Migrations\MigrationLock(),
                    'mig_lock_fail_' . $suffix,
                );

                try {
                    $failMigrator->migrate();
                    self::fail('Expected migration failure');
                } catch (MigrationException $error) {
                    self::assertStringContainsString('001', $error->getMessage());
                    self::assertStringContainsString('failed', $error->getMessage());
                }

                self::assertSame([], $failMigrator->getRepository()->loggedVersions());

                if ($driverName === 'pgsql') {
                    self::assertNull($connection->query(
                        'SELECT 1 FROM information_schema.tables WHERE table_schema = current_schema() AND table_name = ?',
                        [$failTable],
                    )->scalar());
                }

                $connection->execute('DROP TABLE IF EXISTS ' . $quote . $failTable . $quote);
                $connection->execute('DROP TABLE IF EXISTS ' . $quote . $journal . $quote);
            }
        });
    }
}
