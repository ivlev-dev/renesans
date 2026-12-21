<?php

declare(strict_types=1);

namespace Renesans\Validation;

use InvalidArgumentException;
use Renesans\Database\ConnectionInterface;
use UnexpectedValueException;

/**
 * Presence checker backed by a Renesans database connection.
 *
 * Table and column identifiers are validated against a strict ASCII identifier
 * grammar and quoted for the connection driver; lookup values are always passed
 * as bound parameters. Database errors are never converted into a "not found"
 * result: connection/query exceptions propagate to the caller (fail-closed).
 *
 * Semantics:
 * - `exists(..., null)` checks `column IS NULL` (direct calls only; `Exists` and
 *   `Unique` constraints skip `null` values before calling the checker, so
 *   nullable fields are not treated as duplicates through the Validator).
 * - The ignore clause (`ignoreColumn` / `ignoreValue`) is applied only when both
 *   are non-null. It translates to `ignoreColumn <> ?` and therefore does not
 *   exclude rows whose `ignoreColumn` is NULL.
 */
final class DatabasePresenceChecker implements PresenceCheckerInterface
{
    private readonly string $driver;

    /**
     * @param string|null $driver Optional driver override; defaults to ConnectionInterface::getDriverName().
     */
    public function __construct(
        private readonly ConnectionInterface $connection,
        ?string $driver = null,
    ) {
        $this->driver = self::normalizeDriver($driver ?? $connection->getDriverName());
    }

    public function exists(
        string $resource,
        string $column,
        mixed $value,
        ?string $ignoreColumn = null,
        mixed $ignoreValue = null,
    ): bool {
        [$sql, $params] = $this->buildQuery($resource, $column, $value, $ignoreColumn, $ignoreValue, false);

        return $this->connection->query($sql, $params)->first() !== null;
    }

    /**
     * Counts matching rows, optionally excluding the current record.
     *
     * Not part of PresenceCheckerInterface (which only declares exists()), but
     * useful for checks that need the number of conflicting records.
     */
    public function count(
        string $resource,
        string $column,
        mixed $value,
        ?string $ignoreColumn = null,
        mixed $ignoreValue = null,
    ): int {
        [$sql, $params] = $this->buildQuery($resource, $column, $value, $ignoreColumn, $ignoreValue, true);
        $scalar = $this->connection->query($sql, $params)->scalar();

        if (is_int($scalar)) {
            if ($scalar < 0) {
                throw new UnexpectedValueException('Database presence count query returned a negative count');
            }

            return $scalar;
        }

        if (is_string($scalar) && preg_match('/^\d+$/D', $scalar) === 1) {
            return (int) $scalar;
        }

        if (is_float($scalar) && is_finite($scalar) && $scalar >= 0.0 && floor($scalar) === $scalar) {
            return (int) $scalar;
        }

        throw new UnexpectedValueException(sprintf(
            'Database presence count query returned a non-integer value of type %s',
            get_debug_type($scalar),
        ));
    }

    public function driver(): string
    {
        return $this->driver;
    }

    /**
     * @return array{0: string, 1: list<mixed>}
     */
    private function buildQuery(
        string $resource,
        string $column,
        mixed $value,
        ?string $ignoreColumn,
        mixed $ignoreValue,
        bool $count,
    ): array {
        $table = self::quoteIdentifier($resource, $this->driver);
        $quotedColumn = self::quoteIdentifier($column, $this->driver);
        self::assertBindableValue($value, 'value');

        $conditions = [];
        $params = [];

        if ($value === null) {
            $conditions[] = $quotedColumn . ' IS NULL';
        } else {
            $conditions[] = $quotedColumn . ' = ?';
            $params[] = $value;
        }

        if ($ignoreColumn !== null) {
            $quotedIgnoreColumn = self::quoteIdentifier($ignoreColumn, $this->driver);

            if ($ignoreValue !== null) {
                self::assertBindableValue($ignoreValue, 'ignore value');
                $conditions[] = $quotedIgnoreColumn . ' <> ?';
                $params[] = $ignoreValue;
            }
        }

        $sql = ($count ? 'SELECT COUNT(*)' : 'SELECT 1')
            . ' FROM ' . $table
            . ' WHERE ' . implode(' AND ', $conditions);

        if (!$count) {
            $sql .= ' LIMIT 1';
        }

        return [$sql, $params];
    }

    private static function normalizeDriver(string $driver): string
    {
        return match (strtolower(trim($driver))) {
            'postgres', 'postgresql', 'pgsql' => 'pgsql',
            'mysql', 'mariadb' => 'mysql',
            'sqlite', 'sqlite3' => 'sqlite',
            default => throw new InvalidArgumentException(sprintf(
                'Unsupported database driver "%s" for presence checking',
                $driver,
            )),
        };
    }

    /**
     * Quotes a possibly schema-qualified identifier (`schema.table`).
     * Every dot-separated segment must be a simple ASCII SQL identifier.
     */
    private static function quoteIdentifier(string $identifier, string $driver): string
    {
        if ($identifier === '') {
            throw new InvalidArgumentException('SQL identifier must not be empty');
        }

        $quoted = [];

        foreach (explode('.', $identifier) as $segment) {
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $segment) !== 1) {
                throw new InvalidArgumentException(sprintf('Invalid SQL identifier "%s"', $identifier));
            }

            $quoted[] = $driver === 'mysql'
                ? '`' . str_replace('`', '``', $segment) . '`'
                : '"' . str_replace('"', '""', $segment) . '"';
        }

        return implode('.', $quoted);
    }

    /**
     * @phpstan-assert int|float|string|bool|null $value
     */
    private static function assertBindableValue(mixed $value, string $label): void
    {
        if (
            $value === null
            || is_int($value)
            || is_string($value)
            || is_bool($value)
            || (is_float($value) && is_finite($value))
        ) {
            return;
        }

        throw new InvalidArgumentException(sprintf(
            'Database presence checker %s must be a scalar or null, %s given',
            $label,
            get_debug_type($value),
        ));
    }
}
