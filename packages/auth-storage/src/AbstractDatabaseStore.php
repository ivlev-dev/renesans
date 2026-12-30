<?php

declare(strict_types=1);

namespace Renesans\AuthStorage;

use Closure;
use InvalidArgumentException;
use JsonException;
use Renesans\Database\ConnectionInterface;
use Renesans\Database\Exception\DatabaseException;

abstract class AbstractDatabaseStore
{
    protected readonly ConnectionInterface $connection;

    protected readonly string $tablePrefix;

    /**
     * @var Closure(): int
     */
    protected readonly Closure $clock;

    private readonly string $driverName;

    /**
     * @var array<string, string>
     */
    private array $tableCache = [];

    /**
     * @var array<string, string>
     */
    private array $rawTableCache = [];

    /**
     * @var array<string, string>
     */
    private array $columnCache = [];

    /**
     * @var array<string, string>
     */
    private array $sqlCache = [];

    /**
     * @var array<string, true>
     */
    private array $uniqueIndexCache = [];

    /**
     * @param (Closure(): int)|null $clock
     */
    public function __construct(
        ConnectionInterface $connection,
        string $tablePrefix = '',
        ?Closure $clock = null,
    ) {
        TableNames::validatePrefix($tablePrefix);
        $this->connection = $connection;
        $this->tablePrefix = $tablePrefix;
        $this->clock = $clock ?? static fn (): int => time();
        $this->driverName = Dialect::normalizeDriver($connection->getDriverName());
    }

    protected function now(): int
    {
        return ($this->clock)();
    }

    protected function driver(): string
    {
        return $this->driverName;
    }

    protected function table(string $logicalName): string
    {
        return $this->tableCache[$logicalName] ??= Dialect::quoteIdentifier(
            $this->rawTable($logicalName),
            $this->driverName,
        );
    }

    protected function rawTable(string $logicalName): string
    {
        return $this->rawTableCache[$logicalName] ??= TableNames::table($logicalName, $this->tablePrefix);
    }

    protected function column(string $name): string
    {
        return $this->columnCache[$name] ??= Dialect::quoteIdentifier($name, $this->driverName);
    }

    /**
     * @param callable(): string $builder
     */
    protected function cachedSql(string $key, callable $builder): string
    {
        return $this->sqlCache[$key] ??= $builder();
    }

    protected function hasUniqueIndex(string $logicalTable, string $column): bool
    {
        $key = $logicalTable . ':' . $column;

        if (isset($this->uniqueIndexCache[$key])) {
            return true;
        }

        $indexName = $this->tablePrefix . $logicalTable . '_' . $column . '_uidx';
        $tableName = $this->rawTable($logicalTable);

        if ($this->driverName === 'sqlite') {
            $rows = $this->connection->query(
                'PRAGMA index_list(' . Dialect::quoteIdentifier($tableName, $this->driverName) . ')',
            )->rows();
        } elseif ($this->driverName === 'pgsql') {
            $rows = $this->connection->query(
                'SELECT indexname AS name FROM pg_indexes WHERE schemaname = current_schema() AND tablename = ?',
                [$tableName],
            )->rows();
        } else {
            $rows = $this->connection->query(
                'SELECT index_name AS name FROM information_schema.statistics'
                . ' WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ?',
                [$tableName, $indexName],
            )->rows();
        }

        foreach ($rows as $row) {
            $name = $row['name'] ?? $row['NAME'] ?? $row['index_name'] ?? $row['INDEX_NAME'] ?? null;

            if ($name === $indexName) {
                $this->uniqueIndexCache[$key] = true;

                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string> $insertColumns
     * @param list<mixed> $insertValues
     * @param list<string>|null $updateColumns
     * @param list<string>|null $conflictColumns
     */
    protected function upsert(
        string $logicalTable,
        array $insertColumns,
        array $insertValues,
        ?array $updateColumns = null,
        ?array $conflictColumns = null,
    ): int {
        $conflictKey = $conflictColumns === null ? '' : ':' . implode(',', $conflictColumns);
        $key = 'upsert:' . $logicalTable . ':' . implode(',', $insertColumns) . ':'
            . ($updateColumns === null ? '*' : implode(',', $updateColumns)) . $conflictKey;

        $sql = $this->cachedSql($key, function () use ($logicalTable, $insertColumns, $updateColumns, $conflictColumns): string {
            $table = $this->table($logicalTable);
            $columns = [];

            foreach ($insertColumns as $column) {
                $columns[] = $this->column($column);
            }

            $placeholders = implode(', ', array_fill(0, count($insertColumns), '?'));
            $prefix = 'INSERT INTO ' . $table . ' (' . implode(', ', $columns) . ') VALUES (' . $placeholders . ')';
            $targets = $updateColumns;
            $conflict = $conflictColumns ?? AuthSchema::primaryKey($logicalTable);

            if ($targets === null) {
                $targets = [];

                foreach ($insertColumns as $column) {
                    if (!in_array($column, $conflict, true)) {
                        $targets[] = $column;
                    }
                }
            }

            if ($this->driverName === 'mysql') {
                $assignments = [];

                foreach ($targets as $column) {
                    $quoted = $this->column($column);
                    $assignments[] = $quoted . ' = VALUES(' . $quoted . ')';
                }

                return $prefix . ' ON DUPLICATE KEY UPDATE ' . implode(', ', $assignments);
            }

            $primaryColumns = [];

            foreach ($conflict as $column) {
                $primaryColumns[] = $this->column($column);
            }

            $assignments = [];

            foreach ($targets as $column) {
                $quoted = $this->column($column);
                $assignments[] = $quoted . ' = excluded.' . $quoted;
            }

            return $prefix . ' ON CONFLICT (' . implode(', ', $primaryColumns) . ') DO UPDATE SET '
                . implode(', ', $assignments);
        });

        return $this->connection->execute($sql, $insertValues)->affectedRows();
    }

    protected function deleteRow(string $logicalTable, string $keyColumn, string $key): int
    {
        $sql = $this->cachedSql(
            'delete_row:' . $logicalTable . ':' . $keyColumn,
            fn (): string => 'DELETE FROM ' . $this->table($logicalTable)
                . ' WHERE ' . $this->column($keyColumn) . ' = ?',
        );

        return $this->connection->execute($sql, [$key])->affectedRows();
    }

    protected function deleteByColumn(string $logicalTable, string $keyColumn, mixed $value): int
    {
        $sql = $this->cachedSql(
            'delete_column:' . $logicalTable . ':' . $keyColumn,
            fn (): string => 'DELETE FROM ' . $this->table($logicalTable)
                . ' WHERE ' . $this->column($keyColumn) . ' = ?',
        );

        return $this->connection->execute($sql, [$value])->affectedRows();
    }

    /**
     * @param list<string> $keys
     */
    protected function deleteByKeys(string $logicalTable, string $keyColumn, array $keys): int
    {
        if ($keys === []) {
            return 0;
        }

        $keys = array_values(array_unique($keys));
        $removed = 0;

        foreach (array_chunk($keys, 100) as $chunk) {
            $count = count($chunk);
            $sql = $this->cachedSql(
                'delete_keys:' . $logicalTable . ':' . $keyColumn . ':' . $count,
                fn (): string => 'DELETE FROM ' . $this->table($logicalTable)
                    . ' WHERE ' . $this->column($keyColumn) . ' IN ('
                    . implode(', ', array_fill(0, $count, '?')) . ')',
            );
            $removed += $this->connection->execute($sql, $chunk)->affectedRows();
        }

        return $removed;
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function popRow(string $logicalTable, string $keyColumn, string $key): ?array
    {
        $table = $this->table($logicalTable);
        $column = $this->column($keyColumn);

        if ($this->driverName === 'pgsql') {
            $sql = $this->cachedSql(
                'pop_row:' . $logicalTable . ':' . $keyColumn,
                fn (): string => 'DELETE FROM ' . $table . ' WHERE ' . $column . ' = ? RETURNING *',
            );

            return $this->connection->execute($sql, [$key])->first();
        }

        $row = $this->connection->query(
            'SELECT * FROM ' . $table . ' WHERE ' . $column . ' = ?',
            [$key],
        )->first();

        if ($row === null) {
            return null;
        }

        $deleted = $this->connection->execute(
            'DELETE FROM ' . $table . ' WHERE ' . $column . ' = ?',
            [$key],
        );

        return $deleted->affectedRows() === 1 ? $row : null;
    }

    protected function countRows(string $logicalTable): int
    {
        $sql = $this->cachedSql(
            'count:' . $logicalTable,
            fn (): string => 'SELECT COUNT(*) AS aggregate FROM ' . $this->table($logicalTable),
        );
        $row = $this->connection->query($sql)->first();

        if ($row === null) {
            return 0;
        }

        return self::decodeInt($row['aggregate'] ?? null, 'aggregate');
    }

    /**
     * @template T
     * @param callable(): T $operation
     * @param class-string<\Throwable> $exceptionClass
     * @return T
     */
    protected function run(callable $operation, string $message, string $exceptionClass): mixed
    {
        try {
            return $operation();
        } catch (DatabaseException $error) {
            throw new $exceptionClass($message . ': ' . $error->getMessage(), 0, $error);
        }
    }

    protected static function encodeJson(mixed $value): string
    {
        try {
            return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } catch (JsonException $error) {
            throw new InvalidArgumentException('Unable to encode auth storage JSON payload.', 0, $error);
        }
    }

    protected static function decodeJson(mixed $value): mixed
    {
        if (!is_string($value)) {
            throw new InvalidArgumentException('Stored auth storage JSON value is invalid.');
        }

        try {
            return json_decode($value, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            throw new InvalidArgumentException('Stored auth storage JSON value is invalid.', 0, $error);
        }
    }

    /**
     * @return list<string>
     */
    protected static function decodeStringList(mixed $value, string $field, bool $nonEmpty = false): array
    {
        $decoded = self::decodeJson($value);

        if (!is_array($decoded) || !array_is_list($decoded)) {
            throw new InvalidArgumentException(sprintf('Stored auth storage field "%s" must be a list.', $field));
        }

        foreach ($decoded as $item) {
            if (!is_string($item) || ($nonEmpty && $item === '')) {
                throw new InvalidArgumentException(sprintf(
                    'Stored auth storage field "%s" must contain only %sstrings.',
                    $field,
                    $nonEmpty ? 'non-empty ' : '',
                ));
            }
        }

        /** @var list<string> $decoded */
        return $decoded;
    }

    protected static function decodeString(mixed $value, string $field): string
    {
        if (!is_string($value)) {
            throw new InvalidArgumentException(sprintf('Stored auth storage field "%s" must be a string.', $field));
        }

        return $value;
    }

    protected static function decodeNullableString(mixed $value, string $field): ?string
    {
        if ($value === null) {
            return null;
        }

        if (!is_string($value)) {
            throw new InvalidArgumentException(sprintf('Stored auth storage field "%s" must be a string or null.', $field));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $row
     */
    protected static function decodeRequiredField(array $row, string $field): mixed
    {
        if (!array_key_exists($field, $row)) {
            throw new InvalidArgumentException(sprintf('Stored auth storage row is missing required field "%s".', $field));
        }

        return $row[$field];
    }

    protected static function decodeNullableBool(mixed $value, string $field): ?bool
    {
        if ($value === null) {
            return null;
        }

        return self::decodeBool($value, $field);
    }

    protected static function decodeInt(mixed $value, string $field): int
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && preg_match('/^-?\d+$/D', $value) === 1) {
            return (int) $value;
        }

        throw new InvalidArgumentException(sprintf('Stored auth storage field "%s" must be an integer.', $field));
    }

    protected static function decodeNullableInt(mixed $value, string $field): ?int
    {
        if ($value === null) {
            return null;
        }

        return self::decodeInt($value, $field);
    }

    protected static function decodeBool(mixed $value, string $field): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value)) {
            if ($value === 0) {
                return false;
            }

            if ($value === 1) {
                return true;
            }
        }

        if (is_string($value)) {
            $normalized = strtolower(trim($value));

            if (in_array($normalized, ['1', 't', 'true'], true)) {
                return true;
            }

            if (in_array($normalized, ['0', 'f', 'false'], true)) {
                return false;
            }
        }

        throw new InvalidArgumentException(sprintf('Stored auth storage field "%s" must be a boolean.', $field));
    }

    protected static function boolToInt(bool $value): int
    {
        return $value ? 1 : 0;
    }
}
