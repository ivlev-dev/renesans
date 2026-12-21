# Пакет `renesans/database-mysql`

> Сгенерировано `scripts/generate-api-reference.php`. Не редактируйте вручную.

[← API Reference](index.md)

Namespace: `Renesans\Database\Mysql`. Публичных типов: 2.

## `Renesans\Database\Mysql\MysqlConnection`

**final class** · namespace `Renesans\Database\Mysql`

- Реализует: `Renesans\Database\ConnectionInterface`

**Cases / Constants**

- `public const DEFAULT_STATEMENT_CACHE_SIZE = 128`

**Methods**

- `public function beginTransaction(): void`
- `public function close(): void`
- `public function commit(): void`
- `public static function connect(Renesans\Database\ConnectionOptions $options, ?Renesans\EventLoop\EventLoop $loop = null): Renesans\Database\Mysql\MysqlConnection`
- `public function execute(string $sql, array $params = []): Renesans\Database\Result`
- `public function getDriverName(): string`
- `public function inTransaction(): bool`
- `public function isClosed(): bool`
- `public function lastInsertId(): ?string`
- `public function query(string $sql, array $params = []): Renesans\Database\Result`
- `public function rollBack(): void`
- `public function transaction(callable $callback): mixed`

## `Renesans\Database\Mysql\MysqlDriver`

**final class** · namespace `Renesans\Database\Mysql`

- Реализует: `Renesans\Database\DriverInterface`

**Methods**

- `public function connect(Renesans\Database\ConnectionOptions $options, ?Renesans\EventLoop\EventLoop $loop = null): Renesans\Database\ConnectionInterface`
- `public function getName(): string`

