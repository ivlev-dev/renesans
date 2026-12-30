# Redis и кэш

Пакеты: [`renesans/redis`](https://github.com/ivlev-dev/renesans/blob/main/packages/redis/README.md),
[`renesans/cache`](https://github.com/ivlev-dev/renesans/blob/main/packages/cache/README.md).

## Redis-клиент

Корутиновый RESP3-клиент с пулом соединений, pipeline, MULTI/EXEC, pub/sub и Lua. Все операции
выполняются внутри корутины.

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

Есть типизированные хелперы для строк/счётчиков, хэшей, списков, множеств, sorted set, а также
`command()`, `eval()`, `subscribe()`, `getPool()`. `RedisPool` поддерживает `acquire()`, `release()`,
`withConnection()`, `stats()`, `close()`. Пул проверяет владение соединениями (повторный
`release()` игнорируется), `subscribe()` не применяет `commandTimeout` к ожиданию сообщений.

## PSR-6 и PSR-16 кэш

```php
<?php

declare(strict_types=1);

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

Ключи PSR-16 не должны содержать `{}()/\@:`; ключи PSR-6 — только `A-Za-z0-9_.`.
`FileStore` пишет атомарно через временный файл + `rename()`, каталоги `0700`, файлы `0600`;
`FileStore`/`RedisStore` декодируют значения с явным allowlist классов (по умолчанию только
скаляры/массивы). `RedisStore` требует корутину и хранит ключи в namespace
`prefix . 'store:' . substr(sha256(prefix), 0, 16) . ':' . sha256(key)`; пустой `prefix` запрещён.
Прежние ключи старого формата (`prefix . sha256(key)`) после обновления не читаются и не удаляются
`clear()` — выполните одноразовый `SCAN MATCH` + `DEL` старых ключей; дефолт `cache.prefix` в
`CacheServiceProvider` также изменён с `renesans:` на `renesans:cache:`. `RedisClient` для
удалённых хостов включает TLS с проверкой цепочки/имени по умолчанию, для loopback остаётся
plaintext (явный `tls: false` — dev opt-out).

## Сервис-провайдер

```php
<?php

declare(strict_types=1);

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
$cache->set('key', 'value', 10);
```

Провайдер регистрирует `StoreInterface`, `CacheItemPoolInterface`, `CacheInterface`,
`CacheItemPool`, `SimpleCache` и `cache.store.<name>`. Созданные им Redis-клиенты закрываются при
`Application::shutdown()`.

## Redis в других пакетах

Тот же корутиновый `RedisClient` используется production-хранилищами и координацией:

- `renesans/session` — `RedisSessionStore`;
- `renesans/rate-limit` — `RedisRateLimitStore` (атомарные Lua-скрипты);
- `renesans/auth` — `RedisRememberTokenStore`, `RedisApiTokenStore`,
  `RedisPasswordResetStore`, `RedisEmailVerificationStore`;
- `renesans/oauth2-server`/`oauth2-client`/`oidc` — Redis-хранилища клиентов, кодов, токенов,
  состояний/кешей discovery/JWKS, device/PAR/DPoP replay (Lua для consume/revokeFamily);
- `renesans/webauthn`/`two-factor` — `RedisCredentialStore`, `RedisChallengeStore`,
  `RedisTwoFactorStore`, `RedisRecoveryCodeStore`, `RedisTimeStepStore`;
- `renesans/scheduler` — `RedisSchedulerStore` (атомарное занятие минуты и блокировки с TTL);
- `renesans/queue` — `RedisQueueDriver` (ready-list, delayed/reserved ZSET, Lua-операции и
  dead-letter).

Все эти операции выполняются внутри корутины; ошибки оборачиваются в доменные исключения
(`SchedulerStoreException`, `QueueDriverException` и т.п.). Для изоляции окружений и тестов
используйте префиксы ключей.

См. также [`packages/cache/README.md`](https://github.com/ivlev-dev/renesans/blob/main/packages/cache/README.md).
