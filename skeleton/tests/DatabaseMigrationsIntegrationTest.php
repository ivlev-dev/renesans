<?php

declare(strict_types=1);

namespace Skeleton\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Database\ConnectionInterface;
use Renesans\Database\ConnectionOptions;
use Renesans\Database\CoroutineRunner;
use Renesans\Database\Mysql\MysqlDriver;
use Renesans\Database\Postgres\PostgresDriver;
use Renesans\AuthStorage\TableNames;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\Migrations\AbstractMigration;
use Renesans\Migrations\MigrationLoader;
use Throwable;

final class DatabaseMigrationsIntegrationTest extends TestCase
{
    private const string USERS_MIGRATION = '20261216000000_create_users_table';

    private const string AUTH_MIGRATION = '20261216000100_create_auth_tables';

    private EventLoop $loop;

    /**
     * @var list<ConnectionInterface>
     */
    private array $connections = [];

    protected function setUp(): void
    {
        $this->loop = new EventLoop();
        Loop::set($this->loop);
    }

    protected function tearDown(): void
    {
        foreach ($this->connections as $connection) {
            try {
                if (!$connection->isClosed()) {
                    $connection->close();
                }
            } catch (Throwable) {
            }
        }

        $this->connections = [];
        Loop::reset();
    }

    #[Test]
    public function createsAndDropsSchemaOnPostgresWhenAvailable(): void
    {
        if (!class_exists(PostgresDriver::class)) {
            self::markTestSkipped('renesans/database-postgres is not installed.');
        }

        CoroutineRunner::run(function (): void {
            try {
                $connection = (new PostgresDriver())->connect(new ConnectionOptions(
                    'pgsql',
                    $this->env('POSTGRES_HOST', 'postgres'),
                    (int) $this->env('POSTGRES_PORT', '5432'),
                    $this->env('POSTGRES_DB', 'renesans'),
                    $this->env('POSTGRES_USER', 'renesans'),
                    $this->env('POSTGRES_PASSWORD', 'renesans'),
                    [
                        'connect_timeout' => 2.0,
                        'request_timeout' => 10.0,
                        'application_name' => 'renesans-skeleton-migration-tests',
                    ],
                ), $this->loop);
            } catch (Throwable $error) {
                self::markTestSkipped('PostgreSQL server is not available: ' . $error->getMessage());
            }

            $this->connections[] = $connection;
            $schema = 'skeleton_test_' . bin2hex(random_bytes(4));
            $migrations = $this->migrations();
            $connection->execute('CREATE SCHEMA "' . $schema . '"');

            try {
                $connection->execute('SET search_path TO "' . $schema . '"');
                $migrations[self::USERS_MIGRATION]->up($connection);
                $migrations[self::AUTH_MIGRATION]->up($connection);
                $tables = $this->tableNames($connection->query(
                    'SELECT table_name FROM information_schema.tables WHERE table_schema = ?',
                    [$schema],
                )->rows());

                self::assertContains('users', $tables);
                self::assertContains('app_auth_remember_tokens', $tables);
                self::assertContains('app_oauth2_clients', $tables);
                self::assertContains('app_rate_limit_buckets', $tables);

                $columns = $connection->query(
                    'SELECT column_name, data_type FROM information_schema.columns '
                    . 'WHERE table_schema = ? AND table_name = ?',
                    [$schema, 'users'],
                )->rows();
                $userColumns = [];

                foreach ($columns as $column) {
                    $name = $column['column_name'] ?? null;
                    $type = $column['data_type'] ?? null;

                    if (is_string($name) && is_string($type)) {
                        $userColumns[$name] = $type;
                    }
                }

                self::assertSame('integer', $userColumns['id'] ?? null);
                self::assertSame('json', $userColumns['roles'] ?? null);
                self::assertSame('timestamp without time zone', $userColumns['created_at'] ?? null);

                $migrations[self::AUTH_MIGRATION]->down($connection);
                $migrations[self::USERS_MIGRATION]->down($connection);
                $after = $this->tableNames($connection->query(
                    'SELECT table_name FROM information_schema.tables WHERE table_schema = ?',
                    [$schema],
                )->rows());
                self::assertSame([], $after);
            } finally {
                $connection->execute('SET search_path TO public');
                $connection->execute('DROP SCHEMA IF EXISTS "' . $schema . '" CASCADE');
            }
        }, $this->loop);
    }

    #[Test]
    public function createsAndDropsSchemaOnMysqlWhenAvailable(): void
    {
        if (!class_exists(MysqlDriver::class)) {
            self::markTestSkipped('renesans/database-mysql is not installed.');
        }

        CoroutineRunner::run(function (): void {
            try {
                $connection = (new MysqlDriver())->connect(new ConnectionOptions(
                    'mysql',
                    $this->env('MYSQL_HOST', 'mysql'),
                    (int) $this->env('MYSQL_PORT', '3306'),
                    $this->env('MYSQL_DATABASE', 'renesans'),
                    $this->env('MYSQL_USER', 'renesans'),
                    $this->env('MYSQL_PASSWORD', 'renesans'),
                    [
                        'connect_timeout' => 2.0,
                        'request_timeout' => 10.0,
                    ],
                ), $this->loop);
            } catch (Throwable $error) {
                self::markTestSkipped('MySQL server is not available: ' . $error->getMessage());
            }

            $this->connections[] = $connection;
            $migrations = $this->migrations();
            $targets = ['users'];

            foreach (TableNames::ALL as $baseTable) {
                $targets[] = 'app_' . $baseTable;
            }

            $placeholders = implode(', ', array_fill(0, count($targets), '?'));
            $existing = $this->tableNames($connection->query(
                'SELECT table_name FROM information_schema.tables '
                . 'WHERE table_schema = DATABASE() AND table_name IN (' . $placeholders . ')',
                $targets,
            )->rows());

            if ($existing !== []) {
                self::markTestSkipped(
                    'MySQL database already contains skeleton tables: ' . implode(', ', $existing),
                );
            }

            try {
                $migrations[self::USERS_MIGRATION]->up($connection);
                $migrations[self::AUTH_MIGRATION]->up($connection);
                $tables = $this->tableNames($connection->query(
                    'SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()',
                )->rows());

                self::assertContains('users', $tables);
                self::assertContains('app_auth_remember_tokens', $tables);
                self::assertContains('app_oauth2_clients', $tables);
                self::assertContains('app_rate_limit_buckets', $tables);

                $columns = $connection->query(
                    'SELECT column_name, data_type FROM information_schema.columns '
                    . 'WHERE table_schema = DATABASE() AND table_name = ?',
                    ['users'],
                )->rows();
                $userColumns = [];

                foreach ($columns as $column) {
                    $name = $column['column_name'] ?? $column['COLUMN_NAME'] ?? null;
                    $type = $column['data_type'] ?? $column['DATA_TYPE'] ?? null;

                    if (is_string($name) && is_string($type)) {
                        $userColumns[$name] = $type;
                    }
                }

                self::assertSame('int', $userColumns['id'] ?? null);
                self::assertSame('json', $userColumns['roles'] ?? null);
                self::assertSame('datetime', $userColumns['created_at'] ?? null);
            } finally {
                $migrations[self::AUTH_MIGRATION]->down($connection);
                $migrations[self::USERS_MIGRATION]->down($connection);
            }

            $after = $this->tableNames($connection->query(
                'SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()',
            )->rows());

            foreach ($targets as $target) {
                self::assertNotContains($target, $after);
            }
        }, $this->loop);
    }

    /**
     * @return array<string, AbstractMigration>
     */
    private function migrations(): array
    {
        $loaded = (new MigrationLoader([dirname(__DIR__) . '/migrations']))->load();
        $migrations = [];

        foreach ($loaded as $version => $migration) {
            self::assertInstanceOf(AbstractMigration::class, $migration);
            $migrations[$version] = $migration;
        }

        return $migrations;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<string>
     */
    private function tableNames(array $rows): array
    {
        $tables = [];

        foreach ($rows as $row) {
            $name = $row['table_name'] ?? $row['TABLE_NAME'] ?? null;

            if (is_string($name)) {
                $tables[] = $name;
            }
        }

        sort($tables);

        return $tables;
    }

    private function env(string $name, string $default): string
    {
        $value = getenv($name);

        return $value === false || $value === '' ? $default : $value;
    }
}
