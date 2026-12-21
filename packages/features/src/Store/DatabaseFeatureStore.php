<?php

declare(strict_types=1);

namespace Renesans\Features\Store;

use Closure;
use Renesans\Database\ConnectionInterface;
use Renesans\Features\FeatureFlag;
use Renesans\Features\FeatureStoreException;
use Renesans\Features\FeatureStoreInterface;
use Renesans\Features\Internal\FeatureFlagJson;
use Throwable;

final class DatabaseFeatureStore implements FeatureStoreInterface
{
    public const string DEFAULT_TABLE = 'features';

    public const float DEFAULT_CACHE_TTL = 5.0;

    private readonly string $tableName;

    private readonly string $driver;

    private readonly string $quotedTable;

    /**
     * @var Closure(): float
     */
    private readonly Closure $clock;

    /**
     * @var array<string, FeatureFlag>
     */
    private array $cache = [];

    /**
     * @var array<string, true>
     */
    private array $missing = [];

    private bool $cacheComplete = false;

    private ?float $cacheExpiresAt = null;

    /**
     * @param (Closure(): float)|null $clock
     */
    public function __construct(
        private readonly ConnectionInterface $connection,
        string $table = self::DEFAULT_TABLE,
        private readonly float $cacheTtlSeconds = self::DEFAULT_CACHE_TTL,
        ?Closure $clock = null,
    ) {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $table) !== 1) {
            throw new FeatureStoreException(sprintf(
                'Database feature store table name "%s" must be a valid SQL identifier',
                $table,
            ));
        }

        if (!is_finite($cacheTtlSeconds) || $cacheTtlSeconds < 0.0) {
            throw new FeatureStoreException(
                'Database feature store cache TTL must be a finite non-negative number',
            );
        }

        $this->tableName = $table;
        $this->driver = self::normalizeDriver($connection->getDriverName());
        $this->quotedTable = self::quoteIdentifier($table, $this->driver);
        $this->clock = $clock ?? static fn (): float => microtime(true);
    }

    public function get(string $name): ?FeatureFlag
    {
        if ($this->cacheEnabled() && $this->cacheValid()) {
            if (isset($this->cache[$name])) {
                return $this->cache[$name];
            }

            if ($this->cacheComplete || isset($this->missing[$name])) {
                return null;
            }
        }

        $flag = $this->fetchOne($name);

        if ($this->cacheEnabled()) {
            if (!$this->cacheValid()) {
                $this->resetCache();
                $this->cacheExpiresAt = $this->now() + $this->cacheTtlSeconds;
            }

            if ($flag === null) {
                $this->missing[$name] = true;
            } else {
                $this->cache[$name] = $flag;
            }
        }

        return $flag;
    }

    /**
     * @return array<string, FeatureFlag>
     */
    public function all(): array
    {
        if ($this->cacheEnabled() && $this->cacheValid() && $this->cacheComplete) {
            return $this->cache;
        }

        $flags = $this->fetchAll();

        if ($this->cacheEnabled()) {
            $this->cache = $flags;
            $this->missing = [];
            $this->cacheComplete = true;
            $this->cacheExpiresAt = $this->now() + $this->cacheTtlSeconds;
        }

        return $flags;
    }

    public function set(FeatureFlag $flag): void
    {
        $nameColumn = $this->column('name');
        $enabledColumn = $this->column('enabled');
        $configColumn = $this->column('config');
        $updatedAtColumn = $this->column('updated_at');
        $table = $this->quotedTable;
        $config = FeatureFlagJson::encodeConfig($flag);
        $updatedAt = (int) floor($this->now());

        if ($this->driver === 'mysql') {
            $sql = 'INSERT INTO ' . $table . ' (' . $nameColumn . ', ' . $enabledColumn . ', '
                . $configColumn . ', ' . $updatedAtColumn . ') VALUES (?, ?, ?, ?)'
                . ' ON DUPLICATE KEY UPDATE ' . $enabledColumn . ' = VALUES(' . $enabledColumn . '), '
                . $configColumn . ' = VALUES(' . $configColumn . '), '
                . $updatedAtColumn . ' = VALUES(' . $updatedAtColumn . ')';
        } else {
            $sql = 'INSERT INTO ' . $table . ' (' . $nameColumn . ', ' . $enabledColumn . ', '
                . $configColumn . ', ' . $updatedAtColumn . ') VALUES (?, ?, ?, ?)'
                . ' ON CONFLICT (' . $nameColumn . ') DO UPDATE SET '
                . $enabledColumn . ' = excluded.' . $enabledColumn . ', '
                . $configColumn . ' = excluded.' . $configColumn . ', '
                . $updatedAtColumn . ' = excluded.' . $updatedAtColumn;
        }

        $params = [$flag->name, $flag->enabled ? 1 : 0, $config, $updatedAt];

        $this->run(fn (): int => $this->connection->execute($sql, $params)->affectedRows());
        $this->invalidateCache();
    }

    public function delete(string $name): void
    {
        $sql = 'DELETE FROM ' . $this->quotedTable . ' WHERE ' . $this->column('name') . ' = ?';

        $this->run(fn (): int => $this->connection->execute($sql, [$name])->affectedRows());
        $this->invalidateCache();
    }

    public function ensureSchema(): void
    {
        $sql = $this->schemaSql();
        $this->run(fn (): int => $this->connection->execute($sql)->affectedRows());
    }

    public function schemaSql(?string $driver = null): string
    {
        $resolvedDriver = $driver === null ? $this->driver : self::normalizeDriver($driver);
        $table = self::quoteIdentifier($this->tableName, $resolvedDriver);
        $name = self::quoteIdentifier('name', $resolvedDriver);
        $enabled = self::quoteIdentifier('enabled', $resolvedDriver);
        $config = self::quoteIdentifier('config', $resolvedDriver);
        $updatedAt = self::quoteIdentifier('updated_at', $resolvedDriver);

        $sql = 'CREATE TABLE IF NOT EXISTS ' . $table . " (\n"
            . '  ' . $name . ' VARCHAR(255) NOT NULL,' . "\n"
            . '  ' . $enabled . ' SMALLINT NOT NULL,' . "\n"
            . '  ' . $config . ' TEXT NOT NULL,' . "\n"
            . '  ' . $updatedAt . ' BIGINT NOT NULL,' . "\n"
            . '  PRIMARY KEY (' . $name . ')' . "\n"
            . ')';

        if ($resolvedDriver === 'mysql') {
            $sql .= ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';
        }

        return $sql;
    }

    public function invalidateCache(): void
    {
        $this->resetCache();
        $this->cacheExpiresAt = null;
    }

    public function tableName(): string
    {
        return $this->tableName;
    }

    public function cacheEnabled(): bool
    {
        return $this->cacheTtlSeconds > 0.0;
    }

    public function connection(): ConnectionInterface
    {
        return $this->connection;
    }

    private function fetchOne(string $name): ?FeatureFlag
    {
        $sql = 'SELECT ' . $this->columns() . ' FROM ' . $this->quotedTable
            . ' WHERE ' . $this->column('name') . ' = ?';

        $row = $this->run(fn (): ?array => $this->connection->query($sql, [$name])->first());

        if ($row === null) {
            return null;
        }

        return $this->hydrateRow($row);
    }

    /**
     * @return array<string, FeatureFlag>
     */
    private function fetchAll(): array
    {
        $sql = 'SELECT ' . $this->columns() . ' FROM ' . $this->quotedTable
            . ' ORDER BY ' . $this->column('name') . ' ASC';

        $rows = $this->run(fn (): array => $this->connection->query($sql)->rows());
        $flags = [];

        foreach ($rows as $row) {
            $flag = $this->hydrateRow($row);
            $flags[$flag->name] = $flag;
        }

        ksort($flags, SORT_STRING);

        return $flags;
    }

    private function columns(): string
    {
        return $this->column('name') . ', ' . $this->column('enabled') . ', ' . $this->column('config');
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrateRow(array $row): FeatureFlag
    {
        $name = $row['name'] ?? null;

        if (!is_string($name) || trim($name) === '') {
            throw new FeatureStoreException('Stored feature flag "name" must be a non-empty string');
        }

        $enabled = self::decodeBool($row['enabled'] ?? null);
        $config = $row['config'] ?? null;

        if (!is_string($config)) {
            throw new FeatureStoreException('Stored feature flag "config" must be a JSON string');
        }

        return FeatureFlagJson::decodeConfig($name, $enabled, $config);
    }

    private static function decodeBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value)) {
            return $value !== 0;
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

        throw new FeatureStoreException('Stored feature flag "enabled" must be a boolean');
    }

    private function cacheValid(): bool
    {
        return $this->cacheEnabled()
            && $this->cacheExpiresAt !== null
            && $this->now() < $this->cacheExpiresAt;
    }

    private function resetCache(): void
    {
        $this->cache = [];
        $this->missing = [];
        $this->cacheComplete = false;
    }

    private function now(): float
    {
        return ($this->clock)();
    }

    private function column(string $name): string
    {
        return self::quoteIdentifier($name, $this->driver);
    }

    private static function normalizeDriver(string $driver): string
    {
        $normalized = strtolower(trim($driver));

        return match ($normalized) {
            'postgres', 'postgresql', 'pgsql' => 'pgsql',
            'mysql', 'mariadb' => 'mysql',
            'sqlite', 'sqlite3' => 'sqlite',
            default => throw new FeatureStoreException(sprintf(
                'Unsupported database feature store driver "%s"',
                $driver,
            )),
        };
    }

    private static function quoteIdentifier(string $identifier, string $driver): string
    {
        if ($driver === 'mysql') {
            return '`' . $identifier . '`';
        }

        return '"' . $identifier . '"';
    }

    /**
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    private function run(callable $operation): mixed
    {
        try {
            return $operation();
        } catch (FeatureStoreException $error) {
            throw $error;
        } catch (Throwable $error) {
            throw new FeatureStoreException(
                'Database feature store operation failed: ' . $error->getMessage(),
                0,
                $error,
            );
        }
    }
}
