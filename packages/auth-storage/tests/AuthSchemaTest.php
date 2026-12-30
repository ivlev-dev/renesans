<?php

declare(strict_types=1);

namespace Renesans\AuthStorage\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\AuthStorage\AuthSchema;
use Renesans\AuthStorage\TableNames;

final class AuthSchemaTest extends TestCase
{
    #[Test]
    public function validatesTablePrefix(): void
    {
        $schema = new AuthSchema('renesans_auth_');
        self::assertSame('renesans_auth_', $schema->tablePrefix());
        self::assertSame('renesans_auth_oauth2_clients', $schema->table(TableNames::CLIENTS));
        self::assertSame('oauth2_clients', (new AuthSchema())->table(TableNames::CLIENTS));
        self::assertCount(count(TableNames::ALL), $schema->tables());
        self::assertCount(21, TableNames::ALL);

        foreach (['bad-prefix', '1prefix', 'prefix with space', 'x' . str_repeat('a', 16), 'bad`quote'] as $invalid) {
            try {
                new AuthSchema($invalid);
                self::fail('Expected InvalidArgumentException for prefix: ' . $invalid);
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        try {
            $schema->table('unknown_table');
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
    }

    #[Test]
    public function generatesPortableDdlForAllDrivers(): void
    {
        $schema = new AuthSchema('ast_');
        $sqlite = $schema->toSql('sqlite');
        $pgsql = $schema->toSql('pgsql');
        $mysql = $schema->toSql('mysql');

        self::assertSame($sqlite, $schema->statements('sqlite'));
        self::assertSame($pgsql, $schema->toSql('postgres'));
        self::assertNotSame($sqlite, $pgsql);
        self::assertSame($pgsql, $schema->toSql('postgresql'));
        self::assertSame($mysql, $schema->toSql('mariadb'));

        $sqliteSql = implode("\n", $sqlite);
        $pgsqlSql = implode("\n", $pgsql);
        $mysqlSql = implode("\n", $mysql);

        foreach (TableNames::ALL as $table) {
            self::assertStringContainsString('CREATE TABLE IF NOT EXISTS "ast_' . $table . '"', $sqliteSql);
            self::assertStringContainsString('CREATE TABLE IF NOT EXISTS "ast_' . $table . '"', $pgsqlSql);
            self::assertStringContainsString('CREATE TABLE IF NOT EXISTS `ast_' . $table . '`', $mysqlSql);
        }

        self::assertStringContainsString('CREATE INDEX IF NOT EXISTS "ast_oauth2_access_tokens_family_id_idx"', $sqliteSql);
        self::assertStringContainsString('CREATE INDEX IF NOT EXISTS "ast_oauth2_access_tokens_family_id_idx"', $pgsqlSql);
        self::assertStringNotContainsString('CREATE INDEX IF NOT EXISTS', $mysqlSql);
        self::assertStringContainsString('KEY `ast_oauth2_access_tokens_family_id_idx` (`family_id`)', $mysqlSql);
        self::assertStringContainsString('"client_id" VARCHAR(255) NOT NULL', $sqliteSql);
        self::assertStringContainsString('"expires_at" INTEGER NOT NULL', $sqliteSql);
        self::assertStringContainsString('"expires_at" BIGINT NOT NULL', $pgsqlSql);
        self::assertStringContainsString('`expires_at` BIGINT NOT NULL', $mysqlSql);
        self::assertStringContainsString('"enabled" SMALLINT NOT NULL', $pgsqlSql);
        self::assertStringContainsString('PRIMARY KEY ("time_key", "step")', $sqliteSql);
        self::assertStringContainsString('PRIMARY KEY (`time_key`, `step`)', $mysqlSql);
        self::assertStringContainsString('"tokens" REAL NOT NULL', $sqliteSql);
        self::assertStringContainsString('"tokens" DOUBLE PRECISION NOT NULL', $pgsqlSql);
        self::assertStringContainsString('`tokens` DOUBLE NOT NULL', $mysqlSql);
        self::assertStringContainsString('"token_key" VARCHAR(255) NOT NULL', $sqliteSql);
        self::assertStringContainsString('PRIMARY KEY ("storage_key_hash")', $sqliteSql);
        self::assertStringContainsString('"issuer" TEXT NOT NULL', $pgsqlSql);
        self::assertStringContainsString('"dpop_jkt" VARCHAR(255)', $sqliteSql);
        self::assertMatchesRegularExpression('/CREATE TABLE IF NOT EXISTS "ast_oauth2_refresh_tokens".*"auth_time" INTEGER/s', $sqliteSql);
        self::assertMatchesRegularExpression('/CREATE TABLE IF NOT EXISTS "ast_oauth2_refresh_tokens".*"auth_time" BIGINT/s', $pgsqlSql);
        self::assertMatchesRegularExpression('/CREATE TABLE IF NOT EXISTS `ast_oauth2_refresh_tokens`.*`auth_time` BIGINT/s', $mysqlSql);
        self::assertStringContainsString('"require_pushed_authorization_requests" SMALLINT', $pgsqlSql);
        self::assertStringContainsString('`jwks` TEXT', $mysqlSql);
        self::assertStringContainsString('CREATE UNIQUE INDEX IF NOT EXISTS "ast_auth_password_reset_tokens_user_id_uidx"', $sqliteSql);
        self::assertStringContainsString('CREATE UNIQUE INDEX IF NOT EXISTS "ast_auth_email_verification_tokens_user_id_uidx"', $pgsqlSql);
        self::assertStringContainsString('UNIQUE KEY `ast_auth_password_reset_tokens_user_id_uidx` (`user_id`)', $mysqlSql);
        self::assertStringContainsString('"email" VARCHAR(255)', $sqliteSql);
        self::assertStringContainsString('"validator_hash" VARCHAR(255)', $pgsqlSql);

        $drop = $schema->dropSql('sqlite');
        self::assertCount(count(TableNames::ALL), $drop);
        self::assertContains('DROP TABLE IF EXISTS "ast_oauth2_clients"', $drop);
        self::assertContains('DROP TABLE IF EXISTS `ast_oauth2_clients`', $schema->dropSql('mysql'));

        try {
            $schema->toSql('oracle');
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
    }

    #[Test]
    public function exposesPrimaryKeysAndReusesGeneratedDdl(): void
    {
        self::assertSame(['client_id'], AuthSchema::primaryKey(TableNames::CLIENTS));
        self::assertSame(['token_hash'], AuthSchema::primaryKey(TableNames::ACCESS_TOKENS));
        self::assertSame(['time_key', 'step'], AuthSchema::primaryKey(TableNames::TWO_FACTOR_TIME_STEPS));
        self::assertSame(['state_hash'], AuthSchema::primaryKey(TableNames::OAUTH2_CLIENT_STATES));
        self::assertSame(['token_key'], AuthSchema::primaryKey(TableNames::OAUTH2_CLIENT_TOKENS));
        self::assertSame(['state_hash'], AuthSchema::primaryKey(TableNames::OIDC_CLIENT_STATES));
        self::assertSame(['issuer_hash'], AuthSchema::primaryKey(TableNames::OIDC_DISCOVERY_CACHE));
        self::assertSame(['jwks_uri_hash'], AuthSchema::primaryKey(TableNames::OIDC_JWKS_CACHE));
        self::assertSame(['storage_key_hash'], AuthSchema::primaryKey(TableNames::RATE_LIMIT_BUCKETS));

        foreach (TableNames::ALL as $table) {
            self::assertNotEmpty(AuthSchema::primaryKey($table));
        }

        try {
            AuthSchema::primaryKey('unknown_table');
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        $schema = new AuthSchema('cache_');
        self::assertSame($schema->toSql('sqlite'), $schema->toSql('sqlite'));
        self::assertSame($schema->toSql('pgsql'), $schema->toSql('postgres'));
        self::assertSame($schema->dropSql('mysql'), $schema->dropSql('mysql'));
        self::assertSame($schema->dropSql('sqlite'), $schema->dropSql('sqlite'));
    }

    #[Test]
    public function generatesIdempotentSingleStatementsForMigrations(): void
    {
        $schema = new AuthSchema('mig_');

        foreach ($schema->statements('sqlite') as $statement) {
            self::assertStringNotContainsString(';', $statement);
            self::assertTrue(
                str_starts_with($statement, 'CREATE TABLE IF NOT EXISTS')
                || str_starts_with($statement, 'CREATE INDEX IF NOT EXISTS')
                || str_starts_with($statement, 'CREATE UNIQUE INDEX IF NOT EXISTS'),
            );
        }

        foreach ($schema->dropSql('pgsql') as $statement) {
            self::assertStringStartsWith('DROP TABLE IF EXISTS ', $statement);
        }
    }
}
