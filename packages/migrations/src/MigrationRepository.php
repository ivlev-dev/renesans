<?php

declare(strict_types=1);

namespace Renesans\Migrations;

use Renesans\Database\ConnectionInterface;
use Renesans\Migrations\Exception\MigrationException;
use Renesans\Orm\Internal\SqlHelper;

final class MigrationRepository
{
    private const TABLE_PATTERN = '/^[A-Za-z_][A-Za-z0-9_]*$/';

    private readonly string $connectionDriver;

    private readonly string $driver;

    private readonly string $tableName;

    public function __construct(
        private readonly ConnectionInterface $connection,
        string $table = 'migrations',
    ) {
        if (preg_match(self::TABLE_PATTERN, $table) !== 1) {
            throw new MigrationException(sprintf("Invalid migration table name '%s'", $table));
        }

        $this->tableName = $table;
        $this->connectionDriver = $connection->getDriverName();
        $this->driver = SqlHelper::normalizeDriver($this->connectionDriver);
    }

    public function table(): string
    {
        return $this->tableName;
    }

    public function exists(): bool
    {
        if ($this->driver === 'sqlite') {
            $result = $this->connection->query(
                "SELECT name FROM sqlite_master WHERE type = 'table' AND name = ?",
                [$this->tableName],
            );

            return $result->first() !== null;
        }

        if ($this->driver === 'pgsql') {
            $result = $this->connection->query(
                'SELECT 1 FROM information_schema.tables WHERE table_schema = current_schema() AND table_name = ?',
                [$this->tableName],
            );

            return $result->first() !== null;
        }

        if ($this->driver === 'mysql') {
            $result = $this->connection->query(
                'SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?',
                [$this->tableName],
            );

            return $result->first() !== null;
        }

        throw new MigrationException(sprintf("Unsupported database driver '%s'", $this->connectionDriver));
    }

    public function ensureTable(): void
    {
        $sql = match ($this->driver) {
            'pgsql', 'sqlite' => 'CREATE TABLE IF NOT EXISTS ' . SqlHelper::quoteTable($this->tableName, $this->driver) . " (\n"
                . '  "version" VARCHAR(255) PRIMARY KEY,' . "\n"
                . '  "name" VARCHAR(255) NOT NULL,' . "\n"
                . '  "batch" INTEGER NOT NULL,' . "\n"
                . '  "applied_at" VARCHAR(32) NOT NULL,' . "\n"
                . '  "execution_ms" INTEGER NOT NULL DEFAULT 0' . "\n"
                . ')',
            'mysql' => 'CREATE TABLE IF NOT EXISTS ' . SqlHelper::quoteTable($this->tableName, $this->driver) . " (\n"
                . '  `version` VARCHAR(255) NOT NULL,' . "\n"
                . '  `name` VARCHAR(255) NOT NULL,' . "\n"
                . '  `batch` INT NOT NULL,' . "\n"
                . '  `applied_at` VARCHAR(32) NOT NULL,' . "\n"
                . '  `execution_ms` INT NOT NULL DEFAULT 0,' . "\n"
                . '  PRIMARY KEY (`version`)' . "\n"
                . ')',
            default => throw new MigrationException(sprintf("Unsupported database driver '%s'", $this->connectionDriver)),
        };

        $this->connection->execute($sql);
    }

    /**
     * @return list<array{version: string, name: string, batch: int, appliedAt: string, executionMs: int}>
     */
    public function getRan(): array
    {
        if (!$this->exists()) {
            return [];
        }

        $sql = 'SELECT ' . $this->quoted('version') . ', ' . $this->quoted('name') . ', '
            . $this->quoted('batch') . ', ' . $this->quoted('applied_at') . ', ' . $this->quoted('execution_ms')
            . ' FROM ' . SqlHelper::quoteTable($this->tableName, $this->driver)
            . ' ORDER BY ' . $this->quoted('version') . ' ASC';

        $rows = $this->connection->query($sql)->rows();
        $records = [];

        foreach ($rows as $row) {
            $records[] = $this->mapRow($row);
        }

        return $records;
    }

    /**
     * @return list<string>
     */
    public function loggedVersions(): array
    {
        $versions = [];

        foreach ($this->getRan() as $record) {
            $versions[] = $record['version'];
        }

        return $versions;
    }

    /**
     * @param list<string> $knownVersions
     * @return list<string>
     */
    public function getPending(array $knownVersions): array
    {
        $pending = array_values(array_diff($knownVersions, $this->loggedVersions()));
        $pending = array_values(array_unique(array_map(static fn (mixed $version): string => (string) $version, $pending)));
        sort($pending, \SORT_STRING);

        return $pending;
    }

    public function getLastBatch(): ?int
    {
        if (!$this->exists()) {
            return null;
        }

        $sql = 'SELECT MAX(' . $this->quoted('batch') . ') AS max_batch FROM '
            . SqlHelper::quoteTable($this->tableName, $this->driver);
        $value = $this->connection->query($sql)->scalar();

        if ($value === null || $value === '') {
            return null;
        }

        return (int) $value;
    }

    public function getNextBatch(): int
    {
        $last = $this->getLastBatch();

        return $last === null ? 1 : $last + 1;
    }

    /**
     * @return list<array{version: string, name: string, batch: int, appliedAt: string, executionMs: int}>
     */
    public function getByBatch(int $batch): array
    {
        if (!$this->exists()) {
            return [];
        }

        $sql = 'SELECT ' . $this->quoted('version') . ', ' . $this->quoted('name') . ', '
            . $this->quoted('batch') . ', ' . $this->quoted('applied_at') . ', ' . $this->quoted('execution_ms')
            . ' FROM ' . SqlHelper::quoteTable($this->tableName, $this->driver)
            . ' WHERE ' . $this->quoted('batch') . ' = ?'
            . ' ORDER BY ' . $this->quoted('version') . ' DESC';

        $rows = $this->connection->query($sql, [$batch])->rows();
        $records = [];

        foreach ($rows as $row) {
            $records[] = $this->mapRow($row);
        }

        return $records;
    }

    public function log(string $version, string $name, int $batch, int $executionMs, ?string $appliedAt = null): void
    {
        $sql = 'INSERT INTO ' . SqlHelper::quoteTable($this->tableName, $this->driver)
            . ' (' . $this->quoted('version') . ', ' . $this->quoted('name') . ', ' . $this->quoted('batch')
            . ', ' . $this->quoted('applied_at') . ', ' . $this->quoted('execution_ms') . ')'
            . ' VALUES (?, ?, ?, ?, ?)';

        $this->connection->execute($sql, [
            $version,
            $name,
            $batch,
            $appliedAt ?? gmdate('Y-m-d H:i:s'),
            $executionMs,
        ]);
    }

    public function remove(string $version): void
    {
        $sql = 'DELETE FROM ' . SqlHelper::quoteTable($this->tableName, $this->driver)
            . ' WHERE ' . $this->quoted('version') . ' = ?';

        $this->connection->execute($sql, [$version]);
    }

    public function has(string $version): bool
    {
        if (!$this->exists()) {
            return false;
        }

        $sql = 'SELECT ' . $this->quoted('version') . ' FROM ' . SqlHelper::quoteTable($this->tableName, $this->driver)
            . ' WHERE ' . $this->quoted('version') . ' = ?';

        return $this->connection->query($sql, [$version])->first() !== null;
    }

    private function quoted(string $column): string
    {
        return SqlHelper::quoteColumn($column, $this->driver);
    }

    /**
     * @param array<string, mixed> $row
     * @return array{version: string, name: string, batch: int, appliedAt: string, executionMs: int}
     */
    private function mapRow(array $row): array
    {
        return [
            'version' => (string) ($row['version'] ?? ''),
            'name' => (string) ($row['name'] ?? ''),
            'batch' => (int) ($row['batch'] ?? 0),
            'appliedAt' => (string) ($row['applied_at'] ?? ''),
            'executionMs' => (int) ($row['execution_ms'] ?? 0),
        ];
    }
}
