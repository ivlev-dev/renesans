<?php

declare(strict_types=1);

namespace Renesans\Queue;

use InvalidArgumentException;
use Renesans\Database\ConnectionInterface;

final class QueueSchema
{
    public const string DEFAULT_JOBS_TABLE = 'queue_jobs';

    public const string DEFAULT_FAILED_TABLE = 'queue_failed_jobs';

    private const int MAX_PREFIX_LENGTH = 16;

    /**
     * @var array<string, list<string>>
     */
    private array $sqlCache = [];

    /**
     * @var array<string, list<string>>
     */
    private array $dropCache = [];

    private readonly string $tablePrefix;

    private readonly string $jobsBaseName;

    private readonly string $failedBaseName;

    public function __construct(
        string $tablePrefix = '',
        ?string $jobsTable = null,
        ?string $failedTable = null,
    ) {
        self::validatePrefix($tablePrefix);
        $this->tablePrefix = $tablePrefix;
        $this->jobsBaseName = $jobsTable ?? self::DEFAULT_JOBS_TABLE;
        $this->failedBaseName = $failedTable ?? self::DEFAULT_FAILED_TABLE;
        self::validateIdentifier($this->jobsBaseName, 'jobs table');
        self::validateIdentifier($this->failedBaseName, 'failed jobs table');

        if ($this->jobsBaseName === $this->failedBaseName) {
            throw new InvalidArgumentException('Jobs table and failed jobs table names must be different');
        }
    }

    public static function validatePrefix(string $prefix): void
    {
        if ($prefix === '') {
            return;
        }

        if (strlen($prefix) > self::MAX_PREFIX_LENGTH) {
            throw new InvalidArgumentException(sprintf(
                'Queue table prefix must not exceed %d characters.',
                self::MAX_PREFIX_LENGTH,
            ));
        }

        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $prefix) !== 1) {
            throw new InvalidArgumentException(
                'Queue table prefix must contain only letters, digits and underscores and start with a letter or underscore.',
            );
        }
    }

    public static function quoteIdentifier(string $identifier, string $driver): string
    {
        self::validateIdentifier($identifier, 'SQL identifier');

        return $driver === 'mysql' ? '`' . $identifier . '`' : '"' . $identifier . '"';
    }

    public function tablePrefix(): string
    {
        return $this->tablePrefix;
    }

    public function jobsTable(): string
    {
        return $this->tablePrefix . $this->jobsBaseName;
    }

    public function failedTable(): string
    {
        return $this->tablePrefix . $this->failedBaseName;
    }

    /**
     * @return array{jobs: string, failed: string}
     */
    public function tables(): array
    {
        return [
            'jobs' => $this->jobsTable(),
            'failed' => $this->failedTable(),
        ];
    }

    public function create(ConnectionInterface $connection): void
    {
        $driver = self::normalizeDriver($connection->getDriverName());

        foreach ($this->toSql($driver) as $statement) {
            $connection->execute($statement);
        }
    }

    public function drop(ConnectionInterface $connection): void
    {
        $driver = self::normalizeDriver($connection->getDriverName());

        foreach ($this->dropSql($driver) as $statement) {
            $connection->execute($statement);
        }
    }

    /**
     * @return list<string>
     */
    public function toSql(string $driver): array
    {
        if (isset($this->sqlCache[$driver])) {
            return $this->sqlCache[$driver];
        }

        $driver = self::normalizeDriver($driver);

        if (isset($this->sqlCache[$driver])) {
            return $this->sqlCache[$driver];
        }

        $statements = [
            $this->createJobsTableSql($driver),
            $this->createFailedTableSql($driver),
        ];

        foreach ($this->indexes($this->jobsBaseName, ['queue', 'available_at', 'reserved_until'], $driver) as $statement) {
            $statements[] = $statement;
        }

        foreach ($this->indexes($this->failedBaseName, ['queue', 'failed_at'], $driver) as $statement) {
            $statements[] = $statement;
        }

        return $this->sqlCache[$driver] = $statements;
    }

    /**
     * @return list<string>
     */
    public function statements(string $driver): array
    {
        return $this->toSql($driver);
    }

    /**
     * @return list<string>
     */
    public function dropSql(string $driver): array
    {
        if (isset($this->dropCache[$driver])) {
            return $this->dropCache[$driver];
        }

        $driver = self::normalizeDriver($driver);

        if (isset($this->dropCache[$driver])) {
            return $this->dropCache[$driver];
        }

        return $this->dropCache[$driver] = [
            'DROP TABLE IF EXISTS ' . self::quoteIdentifier($this->failedTable(), $driver),
            'DROP TABLE IF EXISTS ' . self::quoteIdentifier($this->jobsTable(), $driver),
        ];
    }

    public static function normalizeDriver(string $driver): string
    {
        if ($driver === 'sqlite' || $driver === 'pgsql' || $driver === 'mysql') {
            return $driver;
        }

        $lower = strtolower(trim($driver));

        return match ($lower) {
            'postgres', 'postgresql', 'pgsql' => 'pgsql',
            'mysql', 'mariadb' => 'mysql',
            'sqlite', 'sqlite3' => 'sqlite',
            default => throw new InvalidArgumentException(sprintf('Unsupported queue database driver "%s".', $driver)),
        };
    }

    private function createJobsTableSql(string $driver): string
    {
        $quotedTable = self::quoteIdentifier($this->jobsTable(), $driver);
        $lines = [
            $this->columnLine('id', 'string:64', false, $driver),
            $this->columnLine('queue', 'string:255', false, $driver),
            $this->columnLine('job_class', 'string:255', false, $driver),
            $this->columnLine('payload', 'text', false, $driver),
            $this->columnLine('attempts', 'int', false, $driver),
            $this->columnLine('max_attempts', 'int', false, $driver),
            $this->columnLine('available_at', 'bigint', false, $driver),
            $this->columnLine('reserved_at', 'bigint', true, $driver),
            $this->columnLine('reserved_until', 'bigint', true, $driver),
            $this->columnLine('reservation_token', 'string:128', true, $driver),
            $this->columnLine('timeout', 'double', true, $driver),
            $this->columnLine('unique_id', 'string:255', true, $driver),
            $this->columnLine('created_at', 'bigint', false, $driver),
            $this->columnLine('failed_at', 'bigint', true, $driver),
            'PRIMARY KEY (' . self::quoteIdentifier('id', $driver) . ')',
        ];

        $this->appendMysqlIndexes($lines, $this->jobsBaseName, ['queue', 'available_at', 'reserved_until'], $driver);

        return 'CREATE TABLE IF NOT EXISTS ' . $quotedTable . " (\n  " . implode(",\n  ", $lines) . "\n)";
    }

    private function createFailedTableSql(string $driver): string
    {
        $quotedTable = self::quoteIdentifier($this->failedTable(), $driver);
        $lines = [
            $this->columnLine('id', 'string:64', false, $driver),
            $this->columnLine('queue', 'string:255', false, $driver),
            $this->columnLine('job_class', 'string:255', false, $driver),
            $this->columnLine('payload', 'text', false, $driver),
            $this->columnLine('attempts', 'int', false, $driver),
            $this->columnLine('max_attempts', 'int', false, $driver),
            $this->columnLine('available_at', 'bigint', false, $driver),
            $this->columnLine('created_at', 'bigint', false, $driver),
            $this->columnLine('failed_at', 'bigint', false, $driver),
            $this->columnLine('exception_class', 'text', true, $driver),
            $this->columnLine('exception_message', 'text', true, $driver),
            'PRIMARY KEY (' . self::quoteIdentifier('id', $driver) . ', ' . self::quoteIdentifier('failed_at', $driver) . ')',
        ];

        $this->appendMysqlIndexes($lines, $this->failedBaseName, ['queue', 'failed_at'], $driver);

        return 'CREATE TABLE IF NOT EXISTS ' . $quotedTable . " (\n  " . implode(",\n  ", $lines) . "\n)";
    }

    /**
     * @param list<string> $lines
     * @param list<string> $columns
     */
    private function appendMysqlIndexes(array &$lines, string $baseName, array $columns, string $driver): void
    {
        if ($driver !== 'mysql') {
            return;
        }

        foreach ($columns as $column) {
            $indexName = $this->indexName($baseName, $column);
            $lines[] = 'KEY ' . self::quoteIdentifier($indexName, $driver)
                . ' (' . self::quoteIdentifier($column, $driver) . ')';
        }
    }

    /**
     * @param list<string> $columns
     * @return list<string>
     */
    private function indexes(string $baseName, array $columns, string $driver): array
    {
        if ($driver === 'mysql') {
            return [];
        }

        $quotedTable = self::quoteIdentifier($this->tablePrefix . $baseName, $driver);
        $statements = [];

        foreach ($columns as $column) {
            $indexName = $this->indexName($baseName, $column);
            $statements[] = 'CREATE INDEX IF NOT EXISTS ' . self::quoteIdentifier($indexName, $driver)
                . ' ON ' . $quotedTable . ' (' . self::quoteIdentifier($column, $driver) . ')';
        }

        return $statements;
    }

    private function columnLine(string $name, string $type, bool $nullable, string $driver): string
    {
        $line = self::quoteIdentifier($name, $driver) . ' ' . $this->columnType($type, $driver);

        if (!$nullable) {
            $line .= ' NOT NULL';
        }

        return $line;
    }

    private function columnType(string $type, string $driver): string
    {
        $parts = explode(':', $type);
        $base = $parts[0];

        return match ($base) {
            'string' => 'VARCHAR(' . ($parts[1] ?? '255') . ')',
            'text' => 'TEXT',
            'int' => $driver === 'mysql' ? 'INT' : 'INTEGER',
            'bigint' => $driver === 'sqlite' ? 'INTEGER' : 'BIGINT',
            'double' => $driver === 'sqlite' ? 'REAL' : ($driver === 'mysql' ? 'DOUBLE' : 'DOUBLE PRECISION'),
            default => throw new InvalidArgumentException(sprintf('Unsupported queue column type "%s".', $type)),
        };
    }

    private function indexName(string $baseName, string $column): string
    {
        return $this->tablePrefix . $baseName . '_' . $column . '_idx';
    }

    private static function validateIdentifier(string $identifier, string $label): void
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $identifier) !== 1) {
            throw new InvalidArgumentException(sprintf(
                'Invalid queue %s name "%s": use only letters, digits and underscores, starting with a letter or underscore.',
                $label,
                $identifier,
            ));
        }
    }
}
