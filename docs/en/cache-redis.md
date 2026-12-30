# Cache and Redis

Renesans has a coroutine RESP3 Redis client (`renesans/redis`) and PSR-6/PSR-16 cache
(`renesans/cache`) with memory, file and Redis stores. All Redis/cache store operations run inside
coroutines (beyond coroutine throws `CoroutineRequiredException`).

## Redis client

```php
<?php

declare(strict_types=1);

use Renesans\EventLoop\Loop;
use Renesans\Redis\RedisClient;
use Renesans\Redis\RedisOptions;
use Renesans\Redis\RedisPoolOptions;
use function Renesans\Coroutine\async;

$client = new RedisClient(
    new RedisOptions(
        host: 'redis',
        port: 6379,
        database: 0,
        connectTimeout: 2.0,
        commandTimeout: 5.0,
    ),
    new RedisPoolOptions(maxConnections: 10, idleTimeout: 60.0, acquireTimeout: 2.0),
);

async(static function () use ($client): void {
    $client->set('user:1', 'Alice', 60);
    $name = $client->get('user:1');

    $client->hset('user:1:profile', ['city' => 'Paris', 'lang' => 'ru']);
    $profile = $client->hgetall('user:1:profile');

    $results = $client->pipeline([
        ['SET', 'counter', '1'],
        ['INCR', 'counter'],
        ['GET', 'counter'],
    ]);

    $client->multi(static function ($tx): void {
        $tx->queue('SET', 'tx:key', '1');
        $tx->queue('INCR', 'tx:key');
    });

    $client->subscribe(['events'], static function (string $channel, string $message): bool {
        return $message !== 'stop';
    });

    $client->close();
});

Loop::run();
```

`RedisOptions` fields: `host`, `port`, `password`, `username`, `database`, `connectTimeout`,
`commandTimeout`, `clientName`, `maxResponseBytes` (default 64 MiB), plus TLS options `tls`,
`tlsCaFile`, `tlsCert`, `tlsKey`, `tlsPassphrase`, `tlsPeerName`, `tlsVerifyPeer` (default `true`),
`tlsVerifyPeerName` (default `true`), `tlsMinVersion` (`'1.2'`/`'1.3'`);
`RedisOptions::fromArray()`/`fromDsn()` accept snake_case/TLS keys and reject conflicting values
without leaking secrets. `RedisPoolOptions`: `maxConnections`, `minConnections` (validated, no
prewarm), `maxIdle`, `idleTimeout`, `acquireTimeout`.

Helpers: strings/counters (`get`, `set`, `setex`, `del`, `exists`, `expire`, `ttl`, `incr`, `decr`),
hashes (`hget`, `hset`, `hmget`, `hgetall`, `hdel`), lists (`lpush`, `rpush`, `lpop`, `rpop`,
`lrange`), sets (`sadd`, `srem`, `smembers`), sorted sets (`zadd`, `zrange`), plus `publish`,
`eval`, `pipeline`, `multi`, `subscribe`, `command`, `getPool`, `close`.

- Pipeline returns results in order; command errors inside pipeline are returned as
  `CommandException` elements, not thrown.
- `multi()` sends `MULTI`/`EXEC`; `DISCARD` is sent on callback exception. Errors during execution
  are returned as result elements.
- Handshake: `AUTH` (when credentials given), `HELLO 3` with fallback to RESP2 (warnings recorded in
  `handshakeWarnings`), `SELECT` for non-zero DB, `CLIENT SETNAME`.
- Missing connection pool slot waits up to `acquireTimeout`, then `PoolTimeoutException`. Closed or
  broken connections are removed from the pool on errors. The pool tracks issued-connection
  ownership (a duplicate/foreign `release()` is ignored and never puts a socket into the idle list
  twice). `subscribe()` uses a dedicated connection and does not apply `commandTimeout` to waiting
  for messages: it waits until a message, `false` from the callback, connection close or coroutine
  cancellation (no automatic reconnect).

## PSR-6/PSR-16 cache

```php
use Renesans\Cache\CacheItemPool;
use Renesans\Cache\SimpleCache;
use Renesans\Cache\Store\FileStore;
use Renesans\Cache\Store\MemoryStore;
use Renesans\Cache\Store\RedisStore;

$fileStore = new FileStore(__DIR__ . '/var/cache', 'app');
$simple = new SimpleCache($fileStore);
$simple->set('user.1', ['name' => 'Alice'], 60);
$value = $simple->get('user.1');

$pool = new CacheItemPool(new MemoryStore());
$item = $pool->getItem('stats');
if (!$item->isHit()) {
    $item->set(['visits' => 10])->expiresAfter(300);
    $pool->save($item);
}

$redisStore = new RedisStore($redisClient, 'app:cache:');
$redisCache = new SimpleCache($redisStore);
```

- `SimpleCache` (PSR-16): `get/set/delete/clear/has/getMultiple/setMultiple/deleteMultiple`;
  `$ttl` is `int` seconds, `DateInterval` or `null`; non-positive TTL deletes the key. PSR-16 keys
  must be non-empty and must not contain `{ } ( ) / \ @ :`.
- `CacheItemPool` (PSR-6): `getItem/getItems/hasItem/clear/deleteItem/deleteItems/save/saveDeferred/
  commit`, plus `getOrSet($key, $factory, $ttl)` with in-process single-flight (concurrent coroutines
  wait for the first computation). PSR-6 keys allow only `A-Za-z0-9_.`.
- `TagAwareCacheItemPool` decorator supports `saveWithTags()`, `invalidateTag()`, `invalidateTags()`;
  tag-index operations are serialized through `LockingCacheItemPoolInterface::withLock`/
  `LockingStoreInterface::withLock` (MemoryStore Mutex, FileStore `flock`, RedisStore distributed
  `SET NX PX` lock released via Lua; third-party stores fall back to an in-process Mutex), avoiding
  lost links and `invalidateTag`/save races.
- Stores implement `StoreInterface` (`get`, `set`, `delete`, `clear`, `has`); optional
  `BatchStoreInterface` adds `getMany/setMany/deleteMany` and `LockingStoreInterface` adds
  `withLock($key, $callback)`. `MemoryStore` is per process;
  `FileStore` writes atomically (temp file + `rename`, files `0600`, new dirs `0700`); `RedisStore`
  stores `serialize()` values under `prefix . 'store:' . substr(sha256(prefix), 0, 16) . ':' . sha256(key)`
  and sets TTL via `SET ... PX`; empty `prefix` is rejected (`RedisStoreException`). **BC/migration:**
  old `prefix . sha256(key)` keys are no longer read and are not removed by `clear()` (run a one-time
  `SCAN MATCH` + `DEL` or keep the old prefix); the provider default `cache.prefix` changed from
  `renesans:` to `renesans:cache:` (old file/Redis entries become misses/orphans).
- **Serialization safety:** values are serialized with PHP `serialize()`, but `unserialize()` is
  given an explicit `allowedClasses` list (default `[]`: only scalars/arrays). Classes/enums must be
  listed in `allowedClasses`; invalid objects are rejected on save or treated as a miss (and removed)
  on read.

## Application provider

```php
use Renesans\Application\Application;
use Renesans\Bindings\Cache\CacheServiceProvider;
use Renesans\Cache\SimpleCache;
use Renesans\Config\Config;
use Renesans\Config\Env;

$app = new Application(__DIR__, new Config([
    'cache' => [
        'default' => 'files',
        'prefix' => 'app:',
        'stores' => [
            'memory' => ['driver' => 'memory'],
            'files' => ['driver' => 'file', 'path' => __DIR__ . '/var/cache'],
            'redis' => [
                'driver' => 'redis',
                'connection' => ['host' => 'redis', 'port' => 6379, 'database' => 0],
            ],
        ],
    ],
]), new Env());

$app->register(new CacheServiceProvider());
$app->boot();
$cache = $app->get(SimpleCache::class);
```

`Renesans\Bindings\Cache\CacheServiceProvider` registers `StoreInterface`,
`CacheItemPoolInterface`, `CacheInterface`, `CacheItemPool`, `SimpleCache` and
`cache.store.<name>`. `cache.default` must be a key in `cache.stores`; `cache.prefix` is a non-empty
prefix (default `renesans:cache:`; empty/whitespace throws `CacheException`) and is the
default prefix (`namespace` for file, `prefix` for Redis). Redis connection can be a config array,
a `redis.connections.<name>` entry, a registered `RedisClient`, or the root `redis` section;
clients created by the provider are closed on `Application::shutdown()`. Redis is optional
(`suggest`) in domain packages that expose Redis adapters.

Related file caches: `ConfigCache` writes a JSON data envelope (`format: 2`, never included/required
as PHP) atomically with `0700`/`0600`, rejects symlinks/foreign owners/group- or world-accessible
files, ignores legacy PHP caches (rebuild with `config:cache`), and invalidates on `.env`/config
changes. Owner verification in `ConfigCache` requires `ext-posix` (`posix_geteuid()`); without it
the cache fails closed (`store()`/`compile()`/`load()` throw `ConfigException`, `isFresh()` is
`false`, `loadIfFresh()` is `null`) unless the explicit unsafe dev opt-in
`ConfigCache::allowInsecureMissingPosixFallback(true)` (`getmyuid()` + `lstat()` mode bits) is
enabled. `ReflectionCache` reads with `allowed_classes=false`, never executes cache files as PHP
and enforces `0700`/`0600`; OpenAPI compiled cache is JSON (`openapi-<sha1>.json`) without PHP code
execution. `FileStore`/`RedisStore` allow objects only via an explicit `allowedClasses` allowlist.

## Limitations

- No Redis Cluster/Sentinel routing or live certificate rotation; single-node TCP/Unix only.
  TLS 1.2+/1.3 is supported (`RedisOptions` `tls*`, `rediss://`/`redis://`) and enabled by default
  for remote hosts with certificate/hostname verification; loopback stays plaintext by default
  (`tls: false` is an explicit dev opt-out). ACL/AUTH (`username`/`password`, `auth`) is supported.
- No automatic reconnect/retry; pool returns/removes connections on errors.
- `minConnections` is validated but not prewarmed; no idle health checks.
- File cache has no background GC and is node-local; `FileStore::clear()` only removes its own
  namespace.
- `RedisStore::clear()` uses `SCAN` + batch `DEL`, which can be slow on large databases.
- In-memory stores are process-local; single-flight only works within a process.
- Cache is not a lock/queue: use Redis locks or `renesans/queue` for distributed coordination.

See also: [Russian Redis guide](../guides/redis.md), [Russian cache guide](../guides/cache.md),
[Redis and cache overview](../guides/redis-cache.md).
