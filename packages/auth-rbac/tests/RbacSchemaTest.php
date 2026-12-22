<?php

declare(strict_types=1);

namespace Renesans\Auth\Rbac\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Auth\Rbac\ConnectionAccessControlExecutor;
use Renesans\Auth\Rbac\RbacSchema;
use stdClass;

final class RbacSchemaTest extends TestCase
{
    #[Test]
    public function generatesPortableIdempotentDdlForAllDrivers(): void
    {
        $schema = new RbacSchema('app_');
        $sqlite = $schema->upSql('sqlite');
        $pgsql = $schema->upSql('pgsql');
        $mysql = $schema->upSql('mysql');

        self::assertSame($sqlite, $schema->statements('sqlite'));
        self::assertSame($schema->upSql('sqlite3'), $sqlite);
        self::assertSame($schema->upSql('postgres'), $pgsql);
        self::assertSame($schema->upSql('postgresql'), $pgsql);
        self::assertSame($schema->upSql('mariadb'), $mysql);

        $sqliteSql = implode("\n", $sqlite);
        $pgsqlSql = implode("\n", $pgsql);
        $mysqlSql = implode("\n", $mysql);

        foreach (RbacSchema::ALL as $table) {
            $prefixed = 'app_' . $table;
            self::assertStringContainsString('CREATE TABLE IF NOT EXISTS "' . $prefixed . '"', $sqliteSql);
            self::assertStringContainsString('CREATE TABLE IF NOT EXISTS "' . $prefixed . '"', $pgsqlSql);
            self::assertStringContainsString('CREATE TABLE IF NOT EXISTS `' . $prefixed . '`', $mysqlSql);
        }

        self::assertStringContainsString(
            'CREATE INDEX IF NOT EXISTS "app_rbac_role_permissions_permission_idx"',
            $sqliteSql,
        );
        self::assertStringContainsString(
            'CREATE INDEX IF NOT EXISTS "app_rbac_role_parents_parent_idx"',
            $pgsqlSql,
        );
        self::assertStringNotContainsString('CREATE INDEX IF NOT EXISTS', $mysqlSql);
        self::assertStringContainsString(
            'KEY `app_rbac_role_permissions_permission_idx` (`permission_name`)',
            $mysqlSql,
        );
        self::assertStringContainsString('ENGINE=InnoDB DEFAULT CHARSET=utf8mb4', $mysqlSql);
        self::assertStringNotContainsString('"', $mysqlSql);

        self::assertStringContainsString('"created_at" INTEGER NOT NULL', $sqliteSql);
        self::assertStringContainsString('"created_at" BIGINT NOT NULL', $pgsqlSql);
        self::assertStringContainsString('`created_at` BIGINT NOT NULL', $mysqlSql);
        self::assertStringContainsString('"description" TEXT DEFAULT NULL', $sqliteSql);
        self::assertStringContainsString('"description" TEXT DEFAULT NULL', $pgsqlSql);
        self::assertStringContainsString('`description` TEXT NULL', $mysqlSql);
        self::assertStringContainsString('PRIMARY KEY ("role_name", "parent_role_name")', $pgsqlSql);
        self::assertStringContainsString('PRIMARY KEY (`user_id`, `role_name`)', $mysqlSql);
        self::assertStringContainsString(
            'CONSTRAINT "app_rbac_role_parents_role_fk" FOREIGN KEY ("role_name") '
            . 'REFERENCES "app_rbac_roles" ("name") ON DELETE CASCADE ON UPDATE CASCADE',
            $pgsqlSql,
        );
        self::assertStringContainsString(
            'CONSTRAINT `app_rbac_role_parents_role_fk` FOREIGN KEY (`role_name`) '
            . 'REFERENCES `app_rbac_roles` (`name`) ON DELETE CASCADE ON UPDATE CASCADE',
            $mysqlSql,
        );
        self::assertStringContainsString('ON DELETE CASCADE ON UPDATE CASCADE', $sqliteSql);
        self::assertStringContainsString('"meta_value" INTEGER NOT NULL', $sqliteSql);
        self::assertStringContainsString('"meta_value" BIGINT NOT NULL', $pgsqlSql);

        foreach ([$sqlite, $pgsql, $mysql] as $statements) {
            self::assertNotEmpty($statements);

            foreach ($statements as $statement) {
                self::assertNotSame('', trim($statement));
                self::assertStringNotContainsString(';', $statement);
                self::assertTrue(
                    str_starts_with($statement, 'CREATE TABLE IF NOT EXISTS')
                    || str_starts_with($statement, 'CREATE INDEX IF NOT EXISTS'),
                );
            }
        }

        foreach ([$sqliteSql, $pgsqlSql, $mysqlSql] as $sql) {
            self::assertStringNotContainsString('AUTOINCREMENT', $sql);
        }

        $drop = $schema->downSql('sqlite');
        self::assertCount(count(RbacSchema::ALL), $drop);
        self::assertStringContainsString('DROP TABLE IF EXISTS "app_rbac_meta"', $drop[0]);
        self::assertStringContainsString(
            'DROP TABLE IF EXISTS "app_rbac_roles"',
            $drop[count($drop) - 1],
        );
        self::assertContains('DROP TABLE IF EXISTS `app_rbac_roles`', $schema->downSql('mysql'));

        foreach ($drop as $statement) {
            self::assertStringStartsWith('DROP TABLE IF EXISTS ', $statement);
        }
    }

    #[Test]
    public function validatesPrefixTableNamesDriversAndAdapterContract(): void
    {
        $schema = new RbacSchema();
        self::assertSame('', $schema->tablePrefix());
        self::assertSame(RbacSchema::ROLES, $schema->table(RbacSchema::ROLES));
        self::assertCount(count(RbacSchema::ALL), $schema->tables());
        self::assertSame(RbacSchema::ROLES, $schema->tables()[RbacSchema::ROLES] ?? null);

        $prefixed = new RbacSchema('renesans_rbac_');
        self::assertSame('renesans_rbac_' . RbacSchema::USER_ROLES, $prefixed->table(RbacSchema::USER_ROLES));

        $invalidPrefixes = [
            'bad-prefix',
            '1prefix',
            'prefix with space',
            str_repeat('a', 17),
            'bad`quote',
        ];

        foreach ($invalidPrefixes as $prefix) {
            try {
                new RbacSchema($prefix);
                self::fail('Expected InvalidArgumentException for prefix: ' . $prefix);
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        try {
            $schema->table('unknown_rbac_table');
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        foreach (['oracle', 'sqlserver', ''] as $driver) {
            try {
                $schema->upSql($driver);
                self::fail('Expected InvalidArgumentException for driver: ' . $driver);
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        try {
            $schema->downSql('oracle');
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            RbacSchema::normalizeDriver('oracle');
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            new ConnectionAccessControlExecutor(new stdClass());
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException $error) {
            self::assertStringContainsString('query()', $error->getMessage());
        }
    }
}
