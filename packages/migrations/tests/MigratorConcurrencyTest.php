<?php

declare(strict_types=1);

namespace Renesans\Migrations\Tests;

require_once __DIR__ . '/TestCase.php';

use PHPUnit\Framework\Attributes\Test;
use Renesans\Database\ConnectionInterface;
use Renesans\Migrations\Exception\MigrationException;
use Renesans\Migrations\MigrationLoader;
use Renesans\Migrations\MigrationRepository;
use Renesans\Migrations\Migrator;
use Renesans\Migrations\Tests\Fixtures\HookedLock;
use Renesans\Migrations\Tests\Fixtures\RacingFirstMigration;
use Renesans\Migrations\Tests\Fixtures\SpyLock;
use Renesans\Migrations\Tests\Fixtures\UnavailableLock;

final class MigratorConcurrencyTest extends TestCase
{
    #[Test]
    public function itRereadsJournalUnderLockAndSkipsMigrationsAppliedByCompetitor(): void
    {
        $this->runCoroutine(function (): void {
            $path = $this->tempDatabasePath();
            $connection = $this->sqliteConnection($path);
            $connection->execute('CREATE TABLE race_log (marker VARCHAR(10) NOT NULL)');
            $directory = $this->tempDirectory();
            $this->writeRaceMigration($directory, '001', 'First');
            $this->writeRaceMigration($directory, '002', 'Second');

            $lock = new HookedLock();
            $lock->onAcquire[] = static function (string $key) use ($connection): void {
                $competitorJournal = new MigrationRepository($connection);
                $competitorJournal->ensureTable();
                $competitorJournal->log('001', 'Applied by competitor', 1, 0);
            };

            $migrator = new Migrator($connection, new MigrationLoader([$directory]), null, $lock, 'race_key');
            self::assertSame(['001', '002'], $migrator->pending());

            $records = $migrator->migrate();

            self::assertSame(['002'], array_column($records, 'version'));
            self::assertSame(['migrated'], array_column($records, 'status'));
            self::assertSame(['002'], $this->markers($connection));
            self::assertSame(['001', '002'], $migrator->getRepository()->loggedVersions());
            self::assertSame(['acquire:race_key', 'release:race_key'], $lock->events);
            self::assertSame([], $migrator->pending());
        });
    }

    #[Test]
    public function itChecksJournalBeforeEachMigrationAndSkipsPartiallyRacedVersion(): void
    {
        $this->runCoroutine(function (): void {
            $path = $this->tempDatabasePath();
            $connection = $this->sqliteConnection($path);
            $connection->execute('CREATE TABLE race_log (marker VARCHAR(10) NOT NULL)');
            $directory = $this->tempDirectory();
            file_put_contents(
                $directory . '/001.php',
                "<?php\n\ndeclare(strict_types=1);\n\nreturn " . var_export(RacingFirstMigration::class, true) . ";\n",
            );
            $this->writeRaceMigration($directory, '002', 'Second');

            RacingFirstMigration::$raceHook = static function (ConnectionInterface $connection): void {
                (new MigrationRepository($connection))->log('002', 'Applied by competitor', 1, 0);
            };

            try {
                $lock = new HookedLock();
                $migrator = new Migrator($connection, new MigrationLoader([$directory]), null, $lock, 'partial_race_key');
                self::assertSame(['001', '002'], $migrator->pending());

                $records = $migrator->migrate();

                self::assertSame(['001', '002'], array_column($records, 'version'));
                self::assertSame(['migrated', 'skipped'], array_column($records, 'status'));
                self::assertSame(['001'], $this->markers($connection));
                self::assertSame(['001', '002'], $migrator->getRepository()->loggedVersions());
                self::assertSame(['acquire:partial_race_key', 'release:partial_race_key'], $lock->events);
            } finally {
                RacingFirstMigration::$raceHook = null;
            }
        });
    }

    #[Test]
    public function itRereadsRollbackCandidatesUnderLockAndSkipsCompetitorRollback(): void
    {
        $this->runCoroutine(function (): void {
            $path = $this->tempDatabasePath();
            $connection = $this->sqliteConnection($path);
            $directory = $this->tempDirectory();
            $this->writeMigration(
                $directory,
                '001',
                'Create race_a',
                ['CREATE TABLE race_a (id INTEGER PRIMARY KEY)'],
                ['DROP TABLE race_a'],
            );
            $this->writeMigration(
                $directory,
                '002',
                'Create race_b',
                ['CREATE TABLE race_b (id INTEGER PRIMARY KEY)'],
                ['DROP TABLE race_b'],
            );

            $migrator = new Migrator($connection, new MigrationLoader([$directory]), null, new SpyLock(), 'k');
            $migrator->migrate();

            $lock = new HookedLock();
            $lock->onAcquire[] = static function (string $key) use ($connection): void {
                (new MigrationRepository($connection))->remove('001');
            };

            $rollbackMigrator = new Migrator($connection, new MigrationLoader([$directory]), null, $lock, 'race_key_rollback');
            $rolledBack = $rollbackMigrator->rollback();

            self::assertSame(['002'], array_column($rolledBack, 'version'));
            self::assertSame(['rolled-back'], array_column($rolledBack, 'status'));
            self::assertSame([], $migrator->getRepository()->loggedVersions());
            self::assertNotNull($this->tableName($connection, 'race_a'));
            self::assertNull($this->tableName($connection, 'race_b'));
            self::assertSame(['acquire:race_key_rollback', 'release:race_key_rollback'], $lock->events);
        });
    }

    #[Test]
    public function itRejectsFreshWithoutWipingWhenCompetitorHoldsLock(): void
    {
        $this->runCoroutine(function (): void {
            $connection = $this->sqliteConnection();
            $directory = $this->tempDirectory();
            $this->writeMigration($directory, '001', 'One', ['CREATE TABLE race_keep (id INTEGER)'], ['DROP TABLE race_keep']);

            $migrator = new Migrator($connection, new MigrationLoader([$directory]), null, new SpyLock(), 'k');
            $migrator->migrate();

            $blocked = new Migrator($connection, new MigrationLoader([$directory]), null, new UnavailableLock(), 'busy_key');

            try {
                $blocked->fresh();
                self::fail('Expected MigrationException');
            } catch (MigrationException $error) {
                self::assertStringContainsString('busy_key', $error->getMessage());
            }

            self::assertNotNull($this->tableName($connection, 'race_keep'));
            self::assertSame(['001'], $migrator->getRepository()->loggedVersions());
        });
    }

    #[Test]
    public function itRunsFreshWipeAndMigrateInsideNestedLock(): void
    {
        $this->runCoroutine(function (): void {
            $connection = $this->sqliteConnection();
            $directory = $this->tempDirectory();
            $this->writeMigration(
                $directory,
                '001',
                'Create race_log',
                ['CREATE TABLE race_log (marker VARCHAR(10) NOT NULL)'],
                ['DROP TABLE race_log'],
            );
            $this->writeRaceMigration($directory, '002', 'Second');

            $lock = new HookedLock();
            $migrator = new Migrator($connection, new MigrationLoader([$directory]), null, $lock, 'fresh_key');
            $migrator->migrate();
            $lock->events = [];

            $records = $migrator->fresh();

            self::assertSame(['001', '002'], array_column($records, 'version'));
            self::assertSame(['migrated', 'migrated'], array_column($records, 'status'));
            self::assertSame(['002'], $this->markers($connection));
            self::assertSame(
                ['acquire:fresh_key', 'acquire:fresh_key', 'release:fresh_key', 'release:fresh_key'],
                $lock->events,
            );
        });
    }

    #[Test]
    public function itKeepsStandardMigrateAndRollbackUnaffectedWithoutRaces(): void
    {
        $this->runCoroutine(function (): void {
            $connection = $this->sqliteConnection();
            $directory = $this->tempDirectory();
            $this->writeMigration($directory, '001', 'One', ['CREATE TABLE race_plain (id INTEGER)'], ['DROP TABLE race_plain']);
            $this->writeMigration($directory, '002', 'Two', ['INSERT INTO race_plain (id) VALUES (5)'], ['DELETE FROM race_plain']);

            $lock = new HookedLock();
            $migrator = new Migrator($connection, new MigrationLoader([$directory]), null, $lock, 'plain_key');

            $migrated = $migrator->migrate();
            self::assertSame(['migrated', 'migrated'], array_column($migrated, 'status'));
            self::assertSame(5, (int) $connection->query('SELECT id FROM race_plain WHERE id = 5')->scalar());

            $rolledBack = $migrator->rollback();
            self::assertSame(['rolled-back', 'rolled-back'], array_column($rolledBack, 'status'));
            self::assertSame([], $migrator->getRepository()->loggedVersions());
            self::assertSame([], $migrator->rollback());
            self::assertSame(
                [
                    'acquire:plain_key',
                    'release:plain_key',
                    'acquire:plain_key',
                    'release:plain_key',
                ],
                $lock->events,
            );
        });
    }

    private function writeRaceMigration(string $directory, string $version, string $description): string
    {
        return $this->writeMigration(
            $directory,
            $version,
            $description,
            ["INSERT INTO race_log (marker) VALUES ('{$version}')"],
            ["DELETE FROM race_log WHERE marker = '{$version}'"],
        );
    }

    /**
     * @return list<string>
     */
    private function markers(ConnectionInterface $connection): array
    {
        $rows = $connection->query('SELECT marker FROM race_log ORDER BY marker')->rows();

        return array_map(static fn (array $row): string => (string) ($row['marker'] ?? ''), $rows);
    }

    private function tableName(ConnectionInterface $connection, string $name): ?string
    {
        $value = $connection->query(
            "SELECT name FROM sqlite_master WHERE type IN ('table', 'view') AND name = ?",
            [$name],
        )->scalar();

        return is_string($value) ? $value : null;
    }
}
