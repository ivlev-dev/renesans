<?php

declare(strict_types=1);

namespace Renesans\Migrations;

use Renesans\Database\ConnectionInterface;
use Renesans\Database\CoroutineRunner;
use Renesans\Migrations\Exception\MigrationException;
use Renesans\Orm\Internal\SqlHelper;

final class SchemaWiper
{
    public function __construct(
        private readonly ConnectionInterface $connection,
    ) {
    }

    /**
     * Drops all user tables, views and materialized views in the current schema.
     *
     * @return list<string> Executed SQL statements.
     */
    public function wipe(): array
    {
        return CoroutineRunner::run(function (): array {
            $driver = SqlHelper::normalizeDriver($this->connection->getDriverName());

            return match ($driver) {
                'sqlite' => $this->wipeSqlite(),
                'pgsql' => $this->wipePostgres(),
                'mysql' => $this->wipeMysql(),
                default => throw new MigrationException(
                    sprintf("Unsupported database driver '%s'", $this->connection->getDriverName()),
                ),
            };
        });
    }

    /**
     * @return list<string>
     */
    private function wipeSqlite(): array
    {
        $rows = $this->connection->query(
            "SELECT name, type FROM sqlite_master WHERE type IN ('table', 'view') AND name NOT LIKE 'sqlite_%' "
            . "ORDER BY CASE type WHEN 'view' THEN 0 ELSE 1 END, name",
        )->rows();
        $foreignKeysRow = $this->connection->query('PRAGMA foreign_keys')->first();
        $foreignKeys = (int) ($foreignKeysRow['foreign_keys'] ?? 1) === 1;
        $statements = [];

        $this->connection->execute('PRAGMA foreign_keys = OFF');

        try {
            foreach ($rows as $row) {
                $name = (string) ($row['name'] ?? '');
                $type = (string) ($row['type'] ?? '');

                if ($name === '') {
                    continue;
                }

                $statement = ($type === 'view' ? 'DROP VIEW IF EXISTS ' : 'DROP TABLE IF EXISTS ')
                    . SqlHelper::quoteTable($name, 'sqlite');

                $this->connection->execute($statement);
                $statements[] = $statement;
            }
        } finally {
            $this->connection->execute('PRAGMA foreign_keys = ' . ($foreignKeys ? 'ON' : 'OFF'));
        }

        return $statements;
    }

    /**
     * @return list<string>
     */
    private function wipePostgres(): array
    {
        $views = $this->connection->query(
            'SELECT viewname AS name FROM pg_catalog.pg_views WHERE schemaname = current_schema() ORDER BY viewname',
        )->rows();
        $materializedViews = $this->connection->query(
            'SELECT matviewname AS name FROM pg_catalog.pg_matviews WHERE schemaname = current_schema() ORDER BY matviewname',
        )->rows();
        $tables = $this->connection->query(
            'SELECT tablename AS name FROM pg_catalog.pg_tables WHERE schemaname = current_schema() ORDER BY tablename',
        )->rows();
        $statements = [];

        foreach ($views as $row) {
            $name = (string) ($row['name'] ?? '');

            if ($name === '') {
                continue;
            }

            $statement = 'DROP VIEW IF EXISTS ' . SqlHelper::quoteTable($name, 'pgsql') . ' CASCADE';
            $this->connection->execute($statement);
            $statements[] = $statement;
        }

        foreach ($materializedViews as $row) {
            $name = (string) ($row['name'] ?? '');

            if ($name === '') {
                continue;
            }

            $statement = 'DROP MATERIALIZED VIEW IF EXISTS ' . SqlHelper::quoteTable($name, 'pgsql') . ' CASCADE';
            $this->connection->execute($statement);
            $statements[] = $statement;
        }

        foreach ($tables as $row) {
            $name = (string) ($row['name'] ?? '');

            if ($name === '') {
                continue;
            }

            $statement = 'DROP TABLE IF EXISTS ' . SqlHelper::quoteTable($name, 'pgsql') . ' CASCADE';
            $this->connection->execute($statement);
            $statements[] = $statement;
        }

        return $statements;
    }

    /**
     * @return list<string>
     */
    private function wipeMysql(): array
    {
        $rows = $this->connection->query(
            'SELECT TABLE_NAME AS name, TABLE_TYPE AS type FROM information_schema.TABLES '
            . 'WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_TYPE, TABLE_NAME',
        )->rows();
        $statements = [];
        $foreignKeyChecks = $this->connection->query(
            'SELECT @@FOREIGN_KEY_CHECKS AS foreign_key_checks',
        )->scalar();
        $restoreValue = $foreignKeyChecks === null || $foreignKeyChecks === ''
            ? 1
            : ((int) $foreignKeyChecks !== 0 ? 1 : 0);

        $this->connection->execute('SET FOREIGN_KEY_CHECKS = 0');

        try {
            foreach ($rows as $row) {
                $name = (string) ($row['name'] ?? $row['TABLE_NAME'] ?? '');
                $type = strtoupper((string) ($row['type'] ?? $row['TABLE_TYPE'] ?? ''));

                if ($name === '') {
                    continue;
                }

                $statement = (str_contains($type, 'VIEW') ? 'DROP VIEW IF EXISTS ' : 'DROP TABLE IF EXISTS ')
                    . SqlHelper::quoteTable($name, 'mysql');

                $this->connection->execute($statement);
                $statements[] = $statement;
            }
        } finally {
            $this->connection->execute('SET FOREIGN_KEY_CHECKS = ' . $restoreValue);
        }

        return $statements;
    }
}
