# Пакет `renesans/cache`

> Сгенерировано `scripts/generate-api-reference.php`. Не редактируйте вручную.

[← API Reference](index.md)

Namespace: `Renesans\Cache`, `Renesans\Cache\Exception`, `Renesans\Cache\Store`. Публичных типов: 15.

## `Renesans\Cache\CacheItem`

**final class** · namespace `Renesans\Cache`

- Реализует: `Psr\Cache\CacheItemInterface`

**Methods**

- `public function __construct(string $key, mixed $default = null)`
- `public function expiresAfter(mixed $time): static`
- `public function expiresAt(mixed $expiration): static`
- `public function get(): mixed`
- `public function getExpiresAt(): ?float`
- `public function getKey(): string`
- `public function getRawValue(): mixed`
- `public static function hit(string $key, mixed $value, ?float $expiresAt = null): Renesans\Cache\CacheItem`
- `public function isExpired(): bool`
- `public function isHit(): bool`
- `public function set(mixed $value): static`

## `Renesans\Cache\CacheItemPool`

**final class** · namespace `Renesans\Cache`

- Реализует: `Psr\Cache\CacheItemPoolInterface`, `Renesans\Cache\LockingCacheItemPoolInterface`

**Methods**

- `public function __construct(Renesans\Cache\Store\StoreInterface $store, string $namespace = '')`
- `public function clear(): bool`
- `public function commit(): bool`
- `public function deleteItem(mixed $key): bool`
- `public function deleteItems(array $keys): bool`
- `public function getItem(mixed $key): Psr\Cache\CacheItemInterface`
- `public function getItems(array $keys = []): iterable`
- `public function getOrSet(string $key, callable $factory, DateInterval|int|null $ttl = null): mixed` — Returns a cached value or computes and stores it with in-process single-flight protection: concurrent coroutines requesting the same key wait for the first computation instead of running the factory again.
- `public function hasItem(mixed $key): bool`
- `public function save(mixed $item): bool`
- `public function saveDeferred(mixed $item): bool`
- `public function withLock(string $key, callable $callback): mixed`

## `Renesans\Cache\Exception\CacheException`

**class** · namespace `Renesans\Cache\Exception`

- Наследует: `RuntimeException`
- Реализует: `Psr\Cache\CacheException`, `Psr\SimpleCache\CacheException`, `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Cache\Exception\InvalidArgumentException`

**final class** · namespace `Renesans\Cache\Exception`

- Наследует: `InvalidArgumentException`
- Реализует: `Psr\Cache\CacheException`, `Psr\Cache\InvalidArgumentException`, `Psr\SimpleCache\CacheException`, `Psr\SimpleCache\InvalidArgumentException`, `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Cache\Exception\RedisStoreException`

**final class** · namespace `Renesans\Cache\Exception`

- Наследует: `Renesans\Cache\Exception\CacheException`
- Реализует: `Psr\Cache\CacheException`, `Psr\SimpleCache\CacheException`, `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Cache\LockingCacheItemPoolInterface`

**interface** · namespace `Renesans\Cache`

**Methods**

- `public function withLock(string $key, callable $callback): mixed`

## `Renesans\Cache\SimpleCache`

**final class** · namespace `Renesans\Cache`

- Реализует: `Psr\SimpleCache\CacheInterface`

**Methods**

- `public function __construct(Renesans\Cache\Store\StoreInterface $store, string $namespace = '')`
- `public function clear(): bool`
- `public function delete(mixed $key): bool`
- `public function deleteMultiple(iterable $keys): bool`
- `public function get(mixed $key, mixed $default = null): mixed`
- `public function getMultiple(iterable $keys, mixed $default = null): iterable`
- `public function has(mixed $key): bool`
- `public function set(mixed $key, mixed $value, mixed $ttl = null): bool`
- `public function setMultiple(iterable $values, mixed $ttl = null): bool`

## `Renesans\Cache\Store\BatchStoreInterface`

**interface** · namespace `Renesans\Cache\Store`

Optional batch extension for stores. Kept separate from StoreInterface so existing third-party stores remain compatible and automatically use the sequential fallback adapter.

- Расширяет интерфейсы: `Renesans\Cache\Store\StoreInterface`

**Methods**

- `public function deleteMany(array $keys): bool`
- `public function getMany(array $keys): array`
- `public function setMany(array $entries): void`

## `Renesans\Cache\Store\CacheEntry`

**final readonly class** · namespace `Renesans\Cache\Store`

**Properties**

- `public readonly ?float $expiresAt`
- `public readonly mixed $value`

**Methods**

- `public function __construct(mixed $value, ?float $expiresAt = null)`

## `Renesans\Cache\Store\FileStore`

**final class** · namespace `Renesans\Cache\Store`

- Реализует: `Renesans\Cache\Store\BatchStoreInterface`, `Renesans\Cache\Store\LockingStoreInterface`, `Renesans\Cache\Store\StoreInterface`

**Methods**

- `public function __construct(string $directory, string $namespace = 'renesans', string $extension = '.cache', array $allowedClasses = [])`
- `public function clear(): bool`
- `public function delete(string $key): bool`
- `public function deleteMany(array $keys): bool`
- `public function get(string $key): ?Renesans\Cache\Store\CacheEntry`
- `public function getMany(array $keys): array`
- `public function has(string $key): bool`
- `public function set(string $key, mixed $value, ?float $expiresAt): void`
- `public function setMany(array $entries): void`
- `public function withLock(string $key, callable $callback): mixed`

## `Renesans\Cache\Store\LockingStoreInterface`

**interface** · namespace `Renesans\Cache\Store`

- Расширяет интерфейсы: `Renesans\Cache\Store\StoreInterface`

**Methods**

- `public function withLock(string $key, callable $callback): mixed`

## `Renesans\Cache\Store\MemoryStore`

**final class** · namespace `Renesans\Cache\Store`

- Реализует: `Renesans\Cache\Store\BatchStoreInterface`, `Renesans\Cache\Store\LockingStoreInterface`, `Renesans\Cache\Store\StoreInterface`

**Methods**

- `public function clear(): bool`
- `public function delete(string $key): bool`
- `public function deleteMany(array $keys): bool`
- `public function get(string $key): ?Renesans\Cache\Store\CacheEntry`
- `public function getMany(array $keys): array`
- `public function has(string $key): bool`
- `public function set(string $key, mixed $value, ?float $expiresAt): void`
- `public function setMany(array $entries): void`
- `public function withLock(string $key, callable $callback): mixed`

## `Renesans\Cache\Store\RedisStore`

**final class** · namespace `Renesans\Cache\Store`

- Реализует: `Renesans\Cache\Store\BatchStoreInterface`, `Renesans\Cache\Store\LockingStoreInterface`, `Renesans\Cache\Store\StoreInterface`

**Methods**

- `public function __construct(Renesans\Redis\RedisClient $redis, string $prefix = 'renesans:cache:', array $allowedClasses = [], int $lockTtlMs = self::LOCK_TTL_MS)`
- `public function clear(): bool`
- `public function delete(string $key): bool`
- `public function deleteMany(array $keys): bool`
- `public function get(string $key): ?Renesans\Cache\Store\CacheEntry`
- `public function getMany(array $keys): array`
- `public function has(string $key): bool`
- `public function set(string $key, mixed $value, ?float $expiresAt): void`
- `public function setMany(array $entries): void`
- `public function withLock(string $key, callable $callback): mixed`

## `Renesans\Cache\Store\StoreInterface`

**interface** · namespace `Renesans\Cache\Store`

**Methods**

- `public function clear(): bool`
- `public function delete(string $key): bool`
- `public function get(string $key): ?Renesans\Cache\Store\CacheEntry`
- `public function has(string $key): bool`
- `public function set(string $key, mixed $value, ?float $expiresAt): void`

## `Renesans\Cache\TagAwareCacheItemPool`

**final class** · namespace `Renesans\Cache`

- Реализует: `Psr\Cache\CacheItemPoolInterface`

**Methods**

- `public function __construct(Psr\Cache\CacheItemPoolInterface $pool, string $indexPrefix = 'renesans_tag_', ?int $indexTtlSeconds = null)`
- `public function clear(): bool`
- `public function commit(): bool`
- `public function deleteItem(mixed $key): bool`
- `public function deleteItems(array $keys): bool`
- `public function getItem(mixed $key): Psr\Cache\CacheItemInterface`
- `public function getItems(array $keys = []): iterable`
- `public function hasItem(mixed $key): bool`
- `public function invalidateTag(string $tag): bool`
- `public function invalidateTags(array $tags): bool`
- `public function save(mixed $item): bool`
- `public function saveDeferred(mixed $item): bool`
- `public function saveWithTags(Psr\Cache\CacheItemInterface $item, array $tags): bool` — Saves an item and associates it with the given tags. Re-saving removes associations that are no longer present.

