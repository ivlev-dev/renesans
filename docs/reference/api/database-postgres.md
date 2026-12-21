# Пакет `renesans/database-postgres`

> Сгенерировано `scripts/generate-api-reference.php`. Не редактируйте вручную.

[← API Reference](index.md)

Namespace: `Renesans\Database\Postgres`. Публичных типов: 2.

## `Renesans\Database\Postgres\PostgresConnection`

**final class** · namespace `Renesans\Database\Postgres`

- Реализует: `Renesans\Database\ConnectionInterface`

**Cases / Constants**

- `public const DEFAULT_STATEMENT_CACHE_SIZE = 128`

**Methods**

- `public function beginTransaction(): void`
- `public function close(): void`
- `public function commit(): void`
- `public function execute(string $sql, array $params = []): Renesans\Database\Result`
- `public function getDriverName(): string`
- `public function inTransaction(): bool`
- `public function isClosed(): bool`
- `public function lastInsertId(): ?string`
- `public static function open(mixed $stream, Renesans\EventLoop\EventLoop $loop, string $user, string $password, string $database, string $applicationName, float $requestTimeout, int $statementCacheSize = self::DEFAULT_STATEMENT_CACHE_SIZE): Renesans\Database\Postgres\PostgresConnection`
- `public function query(string $sql, array $params = []): Renesans\Database\Result`
- `public function rollBack(): void`
- `public function transaction(callable $callback): mixed`

## `Renesans\Database\Postgres\PostgresDriver`

**final class** · namespace `Renesans\Database\Postgres`

- Реализует: `Renesans\Database\DriverInterface`

**Methods**

- `public function connect(Renesans\Database\ConnectionOptions $options, ?Renesans\EventLoop\EventLoop $loop = null): Renesans\Database\ConnectionInterface`
- `public function getName(): string`

