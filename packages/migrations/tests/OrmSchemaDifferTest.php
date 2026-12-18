<?php

declare(strict_types=1);

namespace Renesans\Migrations\Tests;

require_once __DIR__ . '/TestCase.php';

use PHPUnit\Framework\Attributes\Test;
use Renesans\Database\ConnectionInterface;
use Renesans\Migrations\Exception\MigrationException;
use Renesans\Migrations\OrmSchemaDiffer;
use Renesans\Migrations\Tests\Fixtures\DiffEntityV1;
use Renesans\Migrations\Tests\Fixtures\DiffEntityV2;
use Renesans\Migrations\Tests\Fixtures\DiffTag;
use Renesans\Migrations\Tests\Fixtures\DiffUser;
use Renesans\Migrations\Tests\Fixtures\UnsupportedConnection;
use Renesans\Orm\EntityManager;

final class OrmSchemaDifferTest extends TestCase
{
    #[Test]
    public function itGeneratesAndAppliesSchemaOnSqlite(): void
    {
        $this->runCoroutine(function (): void {
            $connection = $this->sqliteConnection();
            $entityManager = new EntityManager($connection);
            $classes = [DiffEntityV1::class, DiffUser::class, DiffTag::class];
            $differ = new OrmSchemaDiffer($entityManager, $classes);

            $diff = $differ->diff();
            self::assertCount(4, $diff['up']);
            self::assertStringContainsString('CREATE TABLE IF NOT EXISTS "diff_entities"', $diff['up'][0]);
            self::assertStringContainsString('diff_users_tags', $diff['up'][3]);
            self::assertSame([], $diff['warnings']);
            self::assertCount(4, $diff['down']);
            self::assertSame('DROP TABLE IF EXISTS "diff_users_tags"', $diff['down'][0]);

            foreach ($diff['up'] as $sql) {
                $connection->execute($sql);
            }

            $after = $differ->diff();
            self::assertSame([], $after['up']);
            self::assertSame([], $after['down']);
            self::assertSame([], $after['warnings']);
        });
    }

    #[Test]
    public function itAddsMissingColumnsAndPreservesExistingData(): void
    {
        $this->runCoroutine(function (): void {
            $connection = $this->sqliteConnection();
            $entityManager = new EntityManager($connection);
            $v1 = new OrmSchemaDiffer($entityManager, [DiffEntityV1::class]);
            foreach ($v1->diff()['up'] as $sql) {
                $connection->execute($sql);
            }
            $connection->execute("INSERT INTO diff_entities (name) VALUES ('kept')");

            $v2 = new OrmSchemaDiffer($entityManager, [DiffEntityV2::class]);
            $diff = $v2->diff();
            self::assertCount(2, $diff['up']);
            self::assertStringContainsString('ALTER TABLE "diff_entities" ADD COLUMN "email"', $diff['up'][0]);
            self::assertStringContainsString('DEFAULT 1', $diff['up'][1]);
            self::assertStringContainsString('DROP COLUMN "email"', $diff['down'][0]);
            self::assertStringContainsString('DROP COLUMN "active"', $diff['down'][1]);
            self::assertSame([], $diff['warnings']);

            foreach ($diff['up'] as $sql) {
                $connection->execute($sql);
            }

            $after = $v2->diff();
            self::assertSame([], $after['up']);
            self::assertSame([], $after['warnings']);
            self::assertSame('kept', $connection->query('SELECT name FROM diff_entities')->scalar());
        });
    }

    #[Test]
    public function itDropsExtraColumnsAndGeneratesRestoreDown(): void
    {
        $this->runCoroutine(function (): void {
            $connection = $this->sqliteConnection();
            $entityManager = new EntityManager($connection);
            $v2 = new OrmSchemaDiffer($entityManager, [DiffEntityV2::class]);
            foreach ($v2->diff()['up'] as $sql) {
                $connection->execute($sql);
            }

            $v1 = new OrmSchemaDiffer($entityManager, [DiffEntityV1::class]);
            $withoutDrop = $v1->diff(false);
            self::assertSame([], $withoutDrop['up']);
            self::assertCount(2, $withoutDrop['warnings']);

            $withDrop = $v1->diff(true);
            self::assertCount(2, $withDrop['up']);
            self::assertStringContainsString('ALTER TABLE "diff_entities" DROP COLUMN "email"', $withDrop['up'][0]);
            self::assertCount(2, $withDrop['down']);
            self::assertStringContainsString('ALTER TABLE "diff_entities" ADD COLUMN "email" VARCHAR(150)', $withDrop['down'][0]);

            foreach ($withDrop['up'] as $sql) {
                $connection->execute($sql);
            }

            $after = $v1->diff(true);
            self::assertSame([], $after['up']);
            self::assertSame([], $after['down']);
            self::assertSame([], $after['warnings']);

            foreach ($withDrop['down'] as $sql) {
                $connection->execute($sql);
            }

            $columns = $connection->query('PRAGMA table_info("diff_entities")')->column(1);
            self::assertContains('email', $columns);
            self::assertContains('active', $columns);
        });
    }

    #[Test]
    public function itReportsWarningsForExtraTablesTypesAndNullability(): void
    {
        $this->runCoroutine(function (): void {
            $connection = $this->sqliteConnection();
            $entityManager = new EntityManager($connection);
            $connection->execute('CREATE TABLE stray_table (id INTEGER)');
            $connection->execute(
                'CREATE TABLE diff_entities (id INTEGER PRIMARY KEY, name INTEGER NULL)',
            );

            $diff = (new OrmSchemaDiffer($entityManager, [DiffEntityV1::class]))->diff();
            self::assertSame([], $diff['up']);
            self::assertSame([], $diff['down']);
            $warnings = implode("\n", $diff['warnings']);
            self::assertStringContainsString("Table 'stray_table'", $warnings);
            self::assertStringContainsString("Column 'diff_entities.name' type differs", $warnings);
            self::assertStringContainsString("Column 'diff_entities.name' nullability differs", $warnings);
        });
    }

    #[Test]
    public function itRejectsUnsupportedDriver(): void
    {
        $entityManager = new EntityManager(new UnsupportedConnection());
        $differ = new OrmSchemaDiffer($entityManager, [DiffEntityV1::class]);
        $this->expectException(MigrationException::class);
        $differ->diff();
    }

    #[Test]
    public function itRejectsEmptyClassNames(): void
    {
        $entityManager = new EntityManager(new UnsupportedConnection());
        $this->expectException(MigrationException::class);
        new OrmSchemaDiffer($entityManager, ['']);
    }

    #[Test]
    public function itDiffsSchemaOnPostgres(): void
    {
        $this->exerciseDriver('pgsql');
    }

    #[Test]
    public function itDiffsSchemaOnMysql(): void
    {
        $this->exerciseDriver('mysql');
    }

    private function exerciseDriver(string $driver): void
    {
        $this->runCoroutine(function () use ($driver): void {
            $connection = $this->connectionForDriver($driver);
            $quote = $driver === 'mysql' ? '`' : '"';
            $entityManager = new EntityManager($connection);
            $allClasses = [DiffEntityV1::class, DiffUser::class, DiffTag::class];

            try {
                $this->dropDiffTables($connection, $quote);

                $differ = new OrmSchemaDiffer($entityManager, $allClasses);
                $diff = $differ->diff();
                self::assertCount(4, $diff['up']);
                self::assertSame([], $diff['warnings']);

                foreach ($diff['up'] as $sql) {
                    $connection->execute($sql);
                }

                $clean = $differ->diff();
                self::assertSame([], $clean['up']);
                self::assertSame([], $clean['down']);
                self::assertSame([], $clean['warnings']);

                $v2Classes = [DiffEntityV2::class, DiffUser::class, DiffTag::class];
                $v2 = new OrmSchemaDiffer($entityManager, $v2Classes);
                $add = $v2->diff();
                self::assertCount(2, $add['up']);
                self::assertStringContainsString('ADD COLUMN', $add['up'][0]);
                self::assertSame([], $add['warnings']);

                foreach ($add['up'] as $sql) {
                    $connection->execute($sql);
                }

                self::assertSame([], $v2->diff()['up']);
                self::assertSame([], $v2->diff()['warnings']);

                $v1 = new OrmSchemaDiffer($entityManager, $allClasses);
                $drop = $v1->diff(true);
                self::assertCount(2, $drop['up']);
                self::assertCount(2, $drop['down']);
                self::assertSame([], $drop['warnings']);

                foreach ($drop['up'] as $sql) {
                    $connection->execute($sql);
                }

                self::assertSame([], $v1->diff(true)['up']);
                self::assertSame([], $v1->diff(true)['warnings']);
            } finally {
                $this->dropDiffTables($connection, $quote);
            }
        });
    }

    private function dropDiffTables(ConnectionInterface $connection, string $quote): void
    {
        $connection->execute('DROP TABLE IF EXISTS ' . $quote . 'diff_users_tags' . $quote);
        $connection->execute('DROP TABLE IF EXISTS ' . $quote . 'diff_users' . $quote);
        $connection->execute('DROP TABLE IF EXISTS ' . $quote . 'diff_tags' . $quote);
        $connection->execute('DROP TABLE IF EXISTS ' . $quote . 'diff_entities' . $quote);
    }
}
