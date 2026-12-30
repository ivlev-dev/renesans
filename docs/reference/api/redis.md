# Пакет `renesans/redis`

> Сгенерировано `scripts/generate-api-reference.php`. Не редактируйте вручную.

[← API Reference](index.md)

Namespace: `Renesans\Redis`, `Renesans\Redis\Exception`. Публичных типов: 13.

## `Renesans\Redis\Exception\CommandException`

**final class** · namespace `Renesans\Redis\Exception`

- Наследует: `Renesans\Redis\Exception\RedisException`
- Реализует: `Stringable`, `Throwable`

**Properties**

- `public readonly string $errorType`

**Methods**

- `public function __construct(string $message, string $errorType = 'ERR', ?Throwable $previous = null)`

## `Renesans\Redis\Exception\ConnectionException`

**class** · namespace `Renesans\Redis\Exception`

- Наследует: `Renesans\Redis\Exception\RedisException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Redis\Exception\CoroutineRequiredException`

**final class** · namespace `Renesans\Redis\Exception`

- Наследует: `LogicException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Redis\Exception\PoolTimeoutException`

**final class** · namespace `Renesans\Redis\Exception`

- Наследует: `Renesans\Redis\Exception\RedisException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Redis\Exception\RedisException`

**class** · namespace `Renesans\Redis\Exception`

- Наследует: `RuntimeException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Redis\Exception\TimeoutException`

**final class** · namespace `Renesans\Redis\Exception`

- Наследует: `Renesans\Redis\Exception\ConnectionException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Redis\Exception\TlsException`

**class** · namespace `Renesans\Redis\Exception`

- Наследует: `Renesans\Redis\Exception\ConnectionException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Redis\RedisClient`

**final class** · namespace `Renesans\Redis`

**Methods**

- `public function __construct(Renesans\Redis\RedisOptions|Renesans\Redis\RedisPool $target, ?Renesans\Redis\RedisPoolOptions $poolOptions = null, ?Renesans\EventLoop\EventLoop $loop = null)`
- `public function close(): void`
- `public function command(string $name, mixed ...$args): mixed`
- `public function decr(string $key, int $by = 1): int`
- `public function del(string ...$keys): int`
- `public function eval(string $script, array $keys = [], array $args = []): mixed`
- `public function exists(string ...$keys): int`
- `public function expire(string $key, int $seconds): bool`
- `public function get(string $key): ?string`
- `public function getPool(): Renesans\Redis\RedisPool`
- `public function hdel(string $key, string ...$fields): int`
- `public function hget(string $key, string $field): ?string`
- `public function hgetall(string $key): array`
- `public function hmget(string $key, string ...$fields): array`
- `public function hset(string $key, array $fields): int`
- `public function incr(string $key, int $by = 1): int`
- `public function lpop(string $key, ?int $count = null): mixed`
- `public function lpush(string $key, mixed ...$values): int`
- `public function lrange(string $key, int $start, int $stop): array`
- `public function multi(callable $callback): array`
- `public function ping(): bool`
- `public function pipeline(array $commands): array`
- `public function publish(string $channel, string $message): int`
- `public function rpop(string $key, ?int $count = null): mixed`
- `public function rpush(string $key, mixed ...$values): int`
- `public function sadd(string $key, mixed ...$members): int`
- `public function set(string $key, mixed $value, ?int $ttlSeconds = null): bool`
- `public function setCommandWrapper(?callable $wrapper): Renesans\Redis\RedisClient`
- `public function setex(string $key, int $ttlSeconds, mixed $value): bool`
- `public function smembers(string $key): array`
- `public function srem(string $key, mixed ...$members): int`
- `public function subscribe(array $channels, callable $callback, array $patterns = []): void`
- `public function ttl(string $key): int`
- `public function zadd(string $key, array $membersScores): int`
- `public function zaddMembers(string $key, array $memberScores): int`
- `public function zaddPairs(string $key, array $pairs): int`
- `public function zrange(string $key, int $start, int $stop, bool $withScores = false): array`

## `Renesans\Redis\RedisConnection`

**final class** · namespace `Renesans\Redis`

**Methods**

- `public function close(): void`
- `public function command(string $name, mixed ...$args): mixed`
- `public static function connect(Renesans\Redis\RedisOptions $options, ?Renesans\EventLoop\EventLoop $loop = null): Renesans\Redis\RedisConnection`
- `public function getHandshakeWarnings(): array`
- `public function getProtocolVersion(): int`
- `public function isClosed(): bool`
- `public function isSubscribed(): bool`
- `public function multi(callable $callback): array`
- `public function pipeline(array $commands): array`
- `public function subscribe(array $channels, callable $callback, array $patterns = []): void`

## `Renesans\Redis\RedisOptions`

**final class** · namespace `Renesans\Redis`

**Cases / Constants**

- `public const float DEFAULT_SUBSCRIBE_RECONNECT_INITIAL_DELAY = 0.1`
- `public const float DEFAULT_SUBSCRIBE_RECONNECT_MAX_DELAY = 2.0`
- `public const float DEFAULT_SUBSCRIBE_RECONNECT_TIMEOUT = 30.0`
- `public const int DEFAULT_MAX_RESPONSE_BYTES = 67108864`

**Properties**

- `public readonly ?string $password`
- `public readonly ?string $tlsCaFile`
- `public readonly ?string $tlsCert`
- `public readonly ?string $tlsKey`
- `public readonly ?string $tlsPassphrase`
- `public readonly ?string $tlsPeerName`
- `public readonly ?string $username`
- `public readonly bool $tls`
- `public readonly bool $tlsVerifyPeer`
- `public readonly bool $tlsVerifyPeerName`
- `public readonly float $commandTimeout`
- `public readonly float $connectTimeout`
- `public readonly float $subscribeReconnectInitialDelay`
- `public readonly float $subscribeReconnectMaxDelay`
- `public readonly float $subscribeReconnectTimeout`
- `public readonly int $database`
- `public readonly int $maxResponseBytes`
- `public readonly int $port`
- `public readonly string $clientName`
- `public readonly string $host`
- `public readonly string $tlsMinVersion`

**Methods**

- `public function __construct(string $host = '127.0.0.1', int $port = 6379, ?string $password = null, ?string $username = null, int $database = 0, float $connectTimeout = 5.0, float $commandTimeout = 30.0, string $clientName = 'renesans-redis', int $maxResponseBytes = self::DEFAULT_MAX_RESPONSE_BYTES, ?bool $tls = null, ?string $tlsCaFile = null, ?string $tlsCert = null, ?string $tlsKey = null, ?string $tlsPassphrase = null, ?string $tlsPeerName = null, bool $tlsVerifyPeer = true, bool $tlsVerifyPeerName = true, string $tlsMinVersion = '1.2', ?string $auth = null, float $subscribeReconnectTimeout = self::DEFAULT_SUBSCRIBE_RECONNECT_TIMEOUT, float $subscribeReconnectInitialDelay = self::DEFAULT_SUBSCRIBE_RECONNECT_INITIAL_DELAY, float $subscribeReconnectMaxDelay = self::DEFAULT_SUBSCRIBE_RECONNECT_MAX_DELAY)`
- `public function __debugInfo(): array`
- `public static function fromArray(array $config): Renesans\Redis\RedisOptions`
- `public static function fromDsn(string $dsn, array $overrides = []): Renesans\Redis\RedisOptions`

## `Renesans\Redis\RedisPool`

**final class** · namespace `Renesans\Redis`

**Methods**

- `public function __construct(Renesans\Redis\RedisOptions $options, ?Renesans\Redis\RedisPoolOptions $poolOptions = null, ?Renesans\EventLoop\EventLoop $loop = null)`
- `public function acquire(): Renesans\Redis\RedisConnection`
- `public function close(): void`
- `public function getOptions(): Renesans\Redis\RedisOptions`
- `public function isClosed(): bool`
- `public function release(Renesans\Redis\RedisConnection $connection): void`
- `public function stats(): array`
- `public function withConnection(callable $callback): mixed`

## `Renesans\Redis\RedisPoolOptions`

**final class** · namespace `Renesans\Redis`

**Properties**

- `public readonly float $acquireTimeout`
- `public readonly float $idleTimeout`
- `public readonly int $maxConnections`
- `public readonly int $maxIdle`
- `public readonly int $minConnections`

**Methods**

- `public function __construct(int $maxConnections = 10, int $minConnections = 0, int $maxIdle = 10, float $idleTimeout = 60.0, float $acquireTimeout = 5.0)`

## `Renesans\Redis\RedisTransaction`

**final class** · namespace `Renesans\Redis`

**Methods**

- `public function commands(): array`
- `public function isEmpty(): bool`
- `public function queue(string $name, mixed ...$args): void`

