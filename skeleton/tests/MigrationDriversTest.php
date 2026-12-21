<?php

declare(strict_types=1);

namespace Skeleton\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\AuthStorage\Dialect;
use Renesans\AuthStorage\TableNames;
use Renesans\Migrations\AbstractMigration;
use Renesans\Migrations\MigrationLoader;
use Skeleton\Tests\Support\RecordingConnection;

final class MigrationDriversTest extends TestCase
{
    private const string USERS_MIGRATION = '20261216000000_create_users_table';

    private const string AUTH_MIGRATION = '20261216000100_create_auth_tables';

    /**
     * @var array<string, AbstractMigration>
     */
    private array $migrations;

    protected function setUp(): void
    {
        $loaded = (new MigrationLoader([dirname(__DIR__) . '/migrations']))->load();
        $migrations = [];

        foreach ($loaded as $version => $migration) {
            self::assertInstanceOf(AbstractMigration::class, $migration);
            $migrations[$version] = $migration;
        }

        $this->migrations = $migrations;
    }

    #[Test]
    public function createsUsersAndAuthTablesWithDriverSpecificSql(): void
    {
        $aliases = [
            'sqlite' => 'sqlite',
            'sqlite3' => 'sqlite',
            'postgres' => 'pgsql',
            'postgresql' => 'pgsql',
            'pgsql' => 'pgsql',
            'mysql' => 'mysql',
            'mariadb' => 'mysql',
        ];

        foreach ($aliases as $alias => $driver) {
            $connection = new RecordingConnection($alias);
            $this->migrations[self::USERS_MIGRATION]->up($connection);
            $this->migrations[self::AUTH_MIGRATION]->up($connection);
            $statements = $connection->statements();

            self::assertNotEmpty($statements, sprintf('Driver alias %s must produce SQL.', $alias));

            foreach ($statements as $statement) {
                self::assertNotSame('', trim($statement));
                self::assertStringNotContainsString(';', $statement);
            }

            $usersSql = implode("\n", array_slice($statements, 0, $driver === 'mysql' ? 1 : 2));
            $authSql = implode("\n", array_slice($statements, $driver === 'mysql' ? 1 : 2));

            $this->assertUsersDdl($driver, $usersSql);
            $this->assertAuthDdl($driver, $authSql);
            $this->assertAllAuthTablesExist($driver, $authSql);
        }
    }

    #[Test]
    public function dropsUsersAndAuthTablesWithDriverQuoting(): void
    {
        foreach (['sqlite', 'postgres', 'mysql'] as $alias) {
            $driver = Dialect::normalizeDriver($alias);
            $connection = new RecordingConnection($alias);
            $this->migrations[self::AUTH_MIGRATION]->down($connection);
            $this->migrations[self::USERS_MIGRATION]->down($connection);
            $statements = $connection->statements();

            self::assertContains(
                'DROP TABLE IF EXISTS ' . Dialect::quoteIdentifier('users', $driver),
                $statements,
            );

            foreach (TableNames::ALL as $baseTable) {
                self::assertContains(
                    'DROP TABLE IF EXISTS ' . Dialect::quoteIdentifier('app_' . $baseTable, $driver),
                    $statements,
                );
            }
        }
    }

    #[Test]
    public function providesSqliteFallbackForDryRunIntrospection(): void
    {
        $users = $this->migrations[self::USERS_MIGRATION];
        $auth = $this->migrations[self::AUTH_MIGRATION];

        self::assertNotEmpty($users->upSql());
        self::assertNotEmpty($users->downSql());
        self::assertNotEmpty($auth->upSql());
        self::assertNotEmpty($auth->downSql());
        self::assertStringContainsString('AUTOINCREMENT', implode("\n", $users->upSql()));
    }

    private function assertUsersDdl(string $driver, string $sql): void
    {
        self::assertStringContainsString('CREATE TABLE IF NOT EXISTS '
            . Dialect::quoteIdentifier('users', $driver), $sql);

        if ($driver === 'sqlite') {
            self::assertStringContainsString('"id" INTEGER PRIMARY KEY AUTOINCREMENT', $sql);
            self::assertStringContainsString('"roles" TEXT NOT NULL DEFAULT \'["user"]\'', $sql);
            self::assertStringContainsString(
                '"permissions" TEXT NOT NULL DEFAULT \'["profile.view","api-tokens.manage"]\'',
                $sql,
            );
            self::assertStringContainsString('"email_verified_at" TEXT DEFAULT NULL', $sql);
            self::assertStringContainsString(
                'CREATE UNIQUE INDEX IF NOT EXISTS "users_email_unique" ON "users" ("email")',
                $sql,
            );
            self::assertStringNotContainsString('AUTO_INCREMENT', $sql);

            return;
        }

        if ($driver === 'pgsql') {
            self::assertStringContainsString('"id" SERIAL PRIMARY KEY', $sql);
            self::assertStringContainsString('"roles" JSON NOT NULL DEFAULT \'["user"]\'::json', $sql);
            self::assertStringContainsString(
                '"permissions" JSON NOT NULL DEFAULT \'["profile.view","api-tokens.manage"]\'::json',
                $sql,
            );
            self::assertStringContainsString('"email_verified_at" TIMESTAMP DEFAULT NULL', $sql);
            self::assertStringContainsString('"created_at" TIMESTAMP DEFAULT NULL', $sql);
            self::assertStringContainsString(
                'CREATE UNIQUE INDEX IF NOT EXISTS "users_email_unique" ON "users" ("email")',
                $sql,
            );
            self::assertStringNotContainsString('AUTOINCREMENT', $sql);
            self::assertStringNotContainsString('`', $sql);

            return;
        }

        self::assertStringContainsString('`id` INT AUTO_INCREMENT PRIMARY KEY', $sql);
        self::assertStringContainsString("`roles` JSON NOT NULL DEFAULT (JSON_ARRAY('user'))", $sql);
        self::assertStringContainsString(
            "`permissions` JSON NOT NULL DEFAULT (JSON_ARRAY('profile.view','api-tokens.manage'))",
            $sql,
        );
        self::assertStringContainsString('`email_verified_at` DATETIME DEFAULT NULL', $sql);
        self::assertStringContainsString('`created_at` DATETIME DEFAULT NULL', $sql);
        self::assertStringContainsString('UNIQUE KEY `users_email_unique` (`email`)', $sql);
        self::assertStringNotContainsString('AUTOINCREMENT', $sql);
        self::assertStringNotContainsString('CREATE UNIQUE INDEX', $sql);
    }

    private function assertAuthDdl(string $driver, string $sql): void
    {
        if ($driver === 'mysql') {
            self::assertStringContainsString('CREATE TABLE IF NOT EXISTS `app_auth_remember_tokens`', $sql);
            self::assertStringContainsString('`expires_at` BIGINT NOT NULL', $sql);
            self::assertStringContainsString('KEY `app_oauth2_access_tokens_family_id_idx` (`family_id`)', $sql);
            self::assertStringNotContainsString('CREATE INDEX', $sql);
            self::assertStringNotContainsString('AUTOINCREMENT', $sql);
            self::assertStringNotContainsString('"', $sql);

            return;
        }

        $quote = '"';
        self::assertStringContainsString(
            'CREATE TABLE IF NOT EXISTS ' . $quote . 'app_auth_remember_tokens' . $quote,
            $sql,
        );
        self::assertStringContainsString(
            'CREATE INDEX IF NOT EXISTS ' . $quote . 'app_oauth2_access_tokens_family_id_idx' . $quote,
            $sql,
        );
        self::assertStringContainsString(
            $quote . 'expires_at' . $quote . ($driver === 'pgsql' ? ' BIGINT NOT NULL' : ' INTEGER NOT NULL'),
            $sql,
        );
        self::assertStringNotContainsString('AUTOINCREMENT', $sql);
        self::assertStringNotContainsString('`', $sql);
    }

    private function assertAllAuthTablesExist(string $driver, string $sql): void
    {
        foreach (TableNames::ALL as $baseTable) {
            $table = Dialect::quoteIdentifier('app_' . $baseTable, $driver);
            self::assertStringContainsString('CREATE TABLE IF NOT EXISTS ' . $table, $sql);
        }
    }
}
