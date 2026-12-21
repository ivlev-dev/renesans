# Пакет `renesans/database-sqlite`

> Сгенерировано `scripts/generate-api-reference.php`. Не редактируйте вручную.

[← API Reference](index.md)

Namespace: `Renesans\Database\Sqlite`. Публичных типов: 2.

## `Renesans\Database\Sqlite\SqliteConnection`

**final class** · namespace `Renesans\Database\Sqlite`

- Реализует: `Renesans\Database\ConnectionInterface`

**Methods**

- `public function __construct(array $config, ?Renesans\EventLoop\EventLoop $loop = null, float $requestTimeout = 30.0)`
- `public function __destruct()`
- `public function beginTransaction(): void`
- `public function close(): void`
- `public function commit(): void`
- `public function execute(string $sql, array $params = []): Renesans\Database\Result`
- `public function getDriverName(): string`
- `public function inTransaction(): bool`
- `public function isClosed(): bool`
- `public function lastInsertId(): ?string`
- `public function query(string $sql, array $params = []): Renesans\Database\Result`
- `public function rollBack(): void`
- `public function transaction(callable $callback): mixed`

## `Renesans\Database\Sqlite\SqliteDriver`

**final class** · namespace `Renesans\Database\Sqlite`

- Реализует: `Renesans\Database\DriverInterface`

**Methods**

- `public function connect(Renesans\Database\ConnectionOptions $options, ?Renesans\EventLoop\EventLoop $loop = null): Renesans\Database\ConnectionInterface`
- `public function getName(): string`

