# Пакет `renesans/database`

> Сгенерировано `scripts/generate-api-reference.php`. Не редактируйте вручную.

[← API Reference](index.md)

Namespace: `Renesans\Database`, `Renesans\Database\Exception`. Публичных типов: 15.

## `Renesans\Database\ConnectionInterface`

**interface** · namespace `Renesans\Database`

**Methods**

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

## `Renesans\Database\ConnectionOptions`

**final class** · namespace `Renesans\Database`

**Properties**

- `public readonly array $options`
- `public readonly int $port`
- `public readonly string $database`
- `public readonly string $driver`
- `public readonly string $host`
- `public readonly string $password`
- `public readonly string $username`

**Methods**

- `public function __construct(string $driver, string $host = '127.0.0.1', int $port = 0, string $database = '', string $username = '', string $password = '', array $options = [])`
- `public static function fromArray(array $config): Renesans\Database\ConnectionOptions`
- `public function getOption(string $key, mixed $default = null): mixed`

## `Renesans\Database\ConnectionPool`

**final class** · namespace `Renesans\Database`

- Реализует: `Renesans\Database\ConnectionInterface`

**Methods**

- `public function __construct(Renesans\Database\DriverInterface $driver, Renesans\Database\ConnectionOptions $options, ?Renesans\Database\PoolOptions $poolOptions = null, ?Renesans\EventLoop\EventLoop $loop = null)`
- `public function beginTransaction(): void`
- `public function close(): void`
- `public function commit(): void`
- `public function execute(string $sql, array $params = []): Renesans\Database\Result`
- `public function getDriverName(): string`
- `public function inTransaction(): bool`
- `public function isClosed(): bool`
- `public function lastInsertId(): ?string`
- `public function pin(): void`
- `public function query(string $sql, array $params = []): Renesans\Database\Result`
- `public function rollBack(): void`
- `public function stats(): array`
- `public function transaction(callable $callback): mixed`
- `public function unpin(): void`

## `Renesans\Database\CoroutineRunner`

**final class** · namespace `Renesans\Database`

**Methods**

- `public static function run(callable $callback, ?Renesans\EventLoop\EventLoop $loop = null): mixed`

## `Renesans\Database\DriverInterface`

**interface** · namespace `Renesans\Database`

**Methods**

- `public function connect(Renesans\Database\ConnectionOptions $options, ?Renesans\EventLoop\EventLoop $loop = null): Renesans\Database\ConnectionInterface`
- `public function getName(): string`

## `Renesans\Database\Exception\ConnectionException`

**final class** · namespace `Renesans\Database\Exception`

- Наследует: `Renesans\Database\Exception\DatabaseException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Database\Exception\CoroutineRequiredException`

**final class** · namespace `Renesans\Database\Exception`

- Наследует: `Renesans\Database\Exception\DatabaseException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Database\Exception\DatabaseException`

**class** · namespace `Renesans\Database\Exception`

- Наследует: `RuntimeException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Database\Exception\DeadlockException`

**final class** · namespace `Renesans\Database\Exception`

- Наследует: `Renesans\Database\Exception\QueryException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Database\Exception\ForeignKeyConstraintViolationException`

**final class** · namespace `Renesans\Database\Exception`

- Наследует: `Renesans\Database\Exception\QueryException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Database\Exception\PoolTimeoutException`

**final class** · namespace `Renesans\Database\Exception`

- Наследует: `Renesans\Database\Exception\DatabaseException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Database\Exception\QueryException`

**class** · namespace `Renesans\Database\Exception`

- Наследует: `Renesans\Database\Exception\DatabaseException`
- Реализует: `Stringable`, `Throwable`

**Methods**

- `public function __construct(string $message, ?string $sql = null, ?Throwable $previous = null)`
- `public function getSql(): ?string`

## `Renesans\Database\Exception\UniqueConstraintViolationException`

**final class** · namespace `Renesans\Database\Exception`

- Наследует: `Renesans\Database\Exception\QueryException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Database\PoolOptions`

**final class** · namespace `Renesans\Database`

**Properties**

- `public readonly float $acquireTimeout`
- `public readonly float $idleTimeout`
- `public readonly float $maxLifetime`
- `public readonly int $maxConnections`
- `public readonly int $maxIdle`
- `public readonly int $minConnections`

**Methods**

- `public function __construct(int $maxConnections = 10, int $minConnections = 0, int $maxIdle = 10, float $idleTimeout = 60.0, float $maxLifetime = 0.0, float $acquireTimeout = 5.0)`

## `Renesans\Database\Result`

**final class** · namespace `Renesans\Database`

**Methods**

- `public function __construct(array $rows = [], int $affectedRows = 0, ?string $lastInsertId = null)`
- `public function affectedRows(): int`
- `public function column(int $index = 0): array`
- `public function first(): ?array`
- `public function lastInsertId(): ?string`
- `public function rowCount(): int`
- `public function rows(): array`
- `public function scalar(): mixed`

