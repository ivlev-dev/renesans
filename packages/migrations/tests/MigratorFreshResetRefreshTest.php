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
use Renesans\Migrations\SchemaWiper;
use Renesans\Migrations\Tests\Fixtures\SpyLock;

final class MigratorFreshResetRefreshTest extends TestCase
{
    #[Test]
    public function itFreshDropsAllTablesAndRerunsMigrations(): void
    {
        $this->runCoroutine(function (): void {
            $connection = $this->sqliteConnection();
            $directory = $this->tempDirectory();
            $this->writeMigration(
                $directory,
                '001',
                'Create items',
                ['CREATE TABLE fresh_items (id INTEGER PRIMARY KEY, name VARCHAR(50))'],
                ['DROP TABLE fresh_items'],
            );
            $this->writeMigration(
                $directory,
                '002',
                'Create notes',
                ['CREATE TABLE fresh_notes (id INTEGER PRIMARY KEY, body TEXT)'],
                ['DROP TABLE fresh_notes'],
            );
            $migrator = new Migrator($connection, new MigrationLoader([$directory]), null, new SpyLock(), 'fresh_key');

            $migrator->migrate();
            $connection->execute("INSERT INTO fresh_items (id, name) VALUES (1, 'old')");
            $connection->execute('CREATE TABLE stray_fresh_table (id INTEGER)');
            self::assertNotNull($this->tableName($connection, 'fresh_items'));
            self::assertNotNull($this->tableName($connection, 'stray_fresh_table'));

            $records = $migrator->fresh();

            self::assertSame(['001', '002'], array_column($records, 'version'));
            self::assertSame(['migrated', 'migrated'], array_column($records, 'status'));
            self::assertNull($this->tableName($connection, 'stray_fresh_table'));
            self::assertNotNull($this->tableName($connection, 'fresh_items'));
            self::assertNotNull($this->tableName($connection, 'fresh_notes'));
            self::assertSame(0, (int) $connection->query('SELECT COUNT(*) FROM fresh_items')->scalar());
            self::assertSame(['001', '002'], $migrator->getRepository()->loggedVersions());
            self::assertSame(1, $migrator->getRepository()->getLastBatch());
        });
    }

    #[Test]
    public function itResetRollsBackAllBatchesAndRefreshReapplies(): void
    {
        $this->runCoroutine(function (): void {
            $connection = $this->sqliteConnection();
            $directory = $this->tempDirectory();
            $this->writeMigration($directory, '001', 'Create a', ['CREATE TABLE reset_a (id INTEGER)'], ['DROP TABLE reset_a']);
            $this->writeMigration($directory, '002', 'Create b', ['CREATE TABLE reset_b (id INTEGER)'], ['DROP TABLE reset_b']);
            $this->writeMigration($directory, '003', 'Create c', ['CREATE TABLE reset_c (id INTEGER)'], ['DROP TABLE reset_c']);
            $migrator = new Migrator($connection, new MigrationLoader([$directory]), null, new SpyLock(), 'reset_key');

            $migrator->migrate(1);
            $migrator->migrate(1);
            $migrator->migrate();
            self::assertSame(3, $migrator->getRepository()->getLastBatch());

            $reset = $migrator->reset();
            self::assertSame(['003', '002', '001'], array_column($reset, 'version'));
            self::assertSame(['rolled-back', 'rolled-back', 'rolled-back'], array_column($reset, 'status'));
            self::assertSame([], $migrator->getRepository()->loggedVersions());
            self::assertTrue($migrator->getRepository()->exists());
            self::assertNull($this->tableName($connection, 'reset_a'));
            self::assertNull($this->tableName($connection, 'reset_b'));
            self::assertNull($this->tableName($connection, 'reset_c'));
            self::assertSame([], $migrator->reset());

            $migrate = $migrator->migrate();
            self::assertSame(['001', '002', '003'], array_column($migrate, 'version'));
            $connection->execute("INSERT INTO reset_a (id) VALUES (7)");

            $refresh = $migrator->refresh();
            self::assertSame(
                ['003', '002', '001', '001', '002', '003'],
                array_column($refresh, 'version'),
            );
            self::assertSame(
                ['rolled-back', 'rolled-back', 'rolled-back', 'migrated', 'migrated', 'migrated'],
                array_column($refresh, 'status'),
            );
            self::assertSame(0, (int) $connection->query('SELECT COUNT(*) FROM reset_a')->scalar());
            self::assertSame(['001', '002', '003'], $migrator->getRepository()->loggedVersions());
            self::assertSame(1, $migrator->getRepository()->getLastBatch());
        });
    }

    #[Test]
    public function itInstallsRepositoryIdempotently(): void
    {
        $this->runCoroutine(function (): void {
            $connection = $this->sqliteConnection();
            $migrator = new Migrator($connection, new MigrationLoader([]), null, new SpyLock(), 'install_key');
            self::assertFalse($migrator->getRepository()->exists());
            $migrator->install();
            $migrator->install();
            self::assertTrue($migrator->getRepository()->exists());
        });
    }

    #[Test]
    public function itWipesSqliteViewsBeforeTables(): void
    {
        $this->runCoroutine(function (): void {
            $connection = $this->sqliteConnection();
            $connection->execute('CREATE TABLE wipe_parent (id INTEGER PRIMARY KEY)');
            $connection->execute('CREATE TABLE wipe_child (id INTEGER PRIMARY KEY, parent_id INTEGER REFERENCES wipe_parent(id))');
            $connection->execute('CREATE VIEW wipe_view AS SELECT id FROM wipe_parent');

            $statements = (new SchemaWiper($connection))->wipe();

            self::assertSame(
                [
                    'DROP VIEW IF EXISTS "wipe_view"',
                    'DROP TABLE IF EXISTS "wipe_child"',
                    'DROP TABLE IF EXISTS "wipe_parent"',
                ],
                $statements,
            );
            self::assertNull($this->tableName($connection, 'wipe_view'));
            self::assertNull($this->tableName($connection, 'wipe_child'));
            self::assertNull($this->tableName($connection, 'wipe_parent'));
        });
    }

    #[Test]
    public function itWipesPostgresAndMysqlSchemasThroughDriverQueries(): void
    {
        $pg = new Fixtures\SchemaStubConnection('pgsql', [
            'pg_catalog.pg_views' => [['name' => 'v_items']],
            'pg_catalog.pg_matviews' => [['name' => 'mv_items']],
            'pg_catalog.pg_tables' => [['name' => 'items'], ['name' => 'users']],
        ]);
        $pgStatements = (new SchemaWiper($pg))->wipe();
        self::assertSame(
            [
                'DROP VIEW IF EXISTS "v_items" CASCADE',
                'DROP MATERIALIZED VIEW IF EXISTS "mv_items" CASCADE',
                'DROP TABLE IF EXISTS "items" CASCADE',
                'DROP TABLE IF EXISTS "users" CASCADE',
            ],
            $pgStatements,
        );
        self::assertSame($pgStatements, array_column($pg->executed, 'sql'));

        $mysql = new Fixtures\SchemaStubConnection('mysql', [
            'information_schema.TABLES' => [
                ['name' => 'v_items', 'type' => 'VIEW'],
                ['name' => 'items', 'type' => 'BASE TABLE'],
            ],
        ]);
        $mysqlStatements = (new SchemaWiper($mysql))->wipe();
        self::assertSame(
            [
                'DROP VIEW IF EXISTS `v_items`',
                'DROP TABLE IF EXISTS `items`',
            ],
            $mysqlStatements,
        );
        self::assertSame(
            ['SET FOREIGN_KEY_CHECKS = 0', 'DROP VIEW IF EXISTS `v_items`', 'DROP TABLE IF EXISTS `items`', 'SET FOREIGN_KEY_CHECKS = 1'],
            array_column($mysql->executed, 'sql'),
        );
    }

    #[Test]
    public function itRejectsWipeOnUnsupportedDriver(): void
    {
        $migrator = new Migrator(new Fixtures\UnsupportedConnection(), new MigrationLoader([]), null, new SpyLock(), 'k');

        $this->expectException(MigrationException::class);
        $migrator->fresh();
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
