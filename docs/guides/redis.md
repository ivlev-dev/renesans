# Redis-клиент

Пакет: [`renesans/redis`](https://github.com/ivlev-dev/renesans/blob/main/packages/redis/README.md). Пространство имён `Renesans\Redis`.
Корутиновый клиент с RESP3 (fallback на RESP2), пулом соединений, pipeline, `MULTI/EXEC`, pub/sub и
Lua. Все операции выполняются внутри корутины; вне корутины бросается
`CoroutineRequiredException`. См. также [кэш](cache.md) и [Redis и кэш](redis-cache.md).

## Быстрый старт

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
        password: null,
        username: null,
        database: 0,
        connectTimeout: 2.0,
        commandTimeout: 5.0,
        clientName: 'renesans-redis',
        maxResponseBytes: 64 * 1024 * 1024,
    ),
    new RedisPoolOptions(
        maxConnections: 10,
        minConnections: 0,
        maxIdle: 10,
        idleTimeout: 60.0,
        acquireTimeout: 2.0,
    ),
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

    $client->close();
});

Loop::run();
```

`RedisOptions::fromArray()` понимает ключи `host`, `port`, `password`, `username`, `database`,
`connect_timeout`, `command_timeout`, `client_name`, `max_response_bytes`. `RedisClient` принимает
также готовый `RedisPool` или `EventLoop`. Есть типизированные хелперы:

- строки/счётчики: `ping()`, `get()`, `set($key, $value, ?int $ttlSeconds = null)`, `setex()`,
  `del(...$keys)`, `exists(...$keys)`, `expire()`, `ttl()`, `incr()`, `decr()`;
- хэши: `hget`, `hset`, `hmget`, `hgetall`, `hdel`;
- списки: `lpush`, `rpush`, `lpop($key, ?int $count = null)`, `rpop`, `lrange`;
- множества: `sadd`, `srem`, `smembers`;
- sorted set: `zadd($key, array $membersScores)` (`score => member`), `zrange()`;
- общее: `publish()`, `eval(string $script, array $keys = [], array $args = [])`, `pipeline()`,
  `multi()`, `subscribe()`, `command(string $name, mixed ...$args)`, `getPool()`, `close()`.

## Транзакции, pipeline, pub/sub

```php
use Renesans\Redis\RedisClient;

// pipeline: ошибки команд возвращаются элементами-CommandException, не бросаются
$results = $client->pipeline([
    ['SET', 'k', '1'],
    ['GET', 'k'],
]);

// MULTI/EXEC: при исключении в callback отправляется DISCARD
$client->multi(static function ($tx): void {
    $tx->queue('SET', 'k', '1');
    $tx->queue('INCR', 'k');
});

// pub/sub: отдельное соединение из пула; false из callback завершает подписку
$client->subscribe(['events'], static function (string $channel, string $message): bool {
    return $message !== 'stop';
});
```

`RedisClient` — фасад над `RedisPool` (`acquire()`, `release()`, `withConnection()`, `stats()`,
`close()`, `isClosed()`, `getOptions()`). `RedisConnection::connect()` делает `AUTH` (если заданы
креды), `HELLO 3` (при ошибке — fallback на RESP2 с записью в `handshakeWarnings`), `SELECT` для
ненулевой БД, `CLIENT SETNAME`. `RedisTransaction` — `queue()`, `commands()`, `isEmpty()`.

## Особенности и ошибки

- `RespDecoder` инкрементально декодирует чанки RESP2/RESP3 (bulk, arrays, maps/sets, push,
  attributes, verbatim, big numbers, doubles, booleans) и ограничивает размер ответа
  `maxResponseBytes` (при превышении соединение закрывается с `ConnectionException`).
- Ошибки команд (`-ERR ...`) в обычных вызовах → `CommandException` с `errorType`; в pipeline/multi
  ошибки выполнения возвращаются элементами результата.
- `subscribe()` берёт отдельное соединение из пула; режим подписки не применяет `commandTimeout`
  к ожиданию сообщений и не завершается по тишине — ждёт до сообщения, возврата `false` из
  callback, закрытия соединения или отмены корутины. Автоматического reconnect нет: разрыв
  соединения завершает подписку; закрытое/подписочное соединение удаляется из пула.
- `withConnection()` при `ConnectionException`/закрытом/подписочном соединении закрывает его.
- `RedisPool` отслеживает владение выданными соединениями: повторный `release()` чужого или уже
  возвращённого соединения игнорируется и не кладёт сокет в idle-пул дважды.
- При исчерпании `maxConnections` `acquire()` ждёт до `acquireTimeout`, затем
  `PoolTimeoutException`. `minConnections` валидируется, но прогрев заранее не выполняется.
- Исключения: `RedisException` (базовое), `CommandException`, `ConnectionException`,
  `TimeoutException`, `PoolTimeoutException`, `CoroutineRequiredException`.

## Применение в экосистеме

Тот же `RedisClient` используют production-хранилища: `renesans/cache` (`RedisStore`),
`renesans/session` (`RedisSessionStore`), `renesans/rate-limit` (`RedisRateLimitStore`),
`renesans/auth`/`auth-storage` (remember/API/reset/verification), `renesans/oauth2-server`/
`oauth2-client`/`oidc`/`webauthn`/`two-factor` (коды, состояния, вызовы, replay-защита),
`renesans/queue` (`RedisQueueDriver`), `renesans/scheduler` (`RedisSchedulerStore`) и
`renesans/http-core` (`RedisResponseCacheStore`). Для изоляции окружений используйте префиксы ключей.

## Ограничения

- Только корутины: синхронного блокирующего API нет; из CLI оборачивайте в `CoroutineRunner`/
  `async` + `Loop::run()`.
- Нет Cluster/Sentinel-маршрутизации и ротации сертификатов на лету; TLS (`rediss://`/опции `tls*`,
  TLS 1.2+/1.3) и ACL/AUTH поддерживаются (см. раздел ниже). Подключение — к одному узлу.
- Pub/sub работает только пока открыто соединение и корутина (без `commandTimeout` и без
  автопереподключения); сообщения не персистентны.
- `MULTI` в Redis не откатывает ошибки выполнения команд — проверяйте элементы результата.
- Пул не прогревает `minConnections` и не выполняет health-check idle-соединений; закрытые/битые
  соединения удаляются при ошибках.
- Нет автоматического retry на сетевые сбои и переподключения после разрыва (кроме возврата
  соединения в пул при успешных операциях).
- `maxResponseBytes` ограничивает один ответ (по умолчанию 64 MiB); большие `KEYS`/`LRANGE`
  могут привести к `ConnectionException` и разрыву соединения.

## Тесты

Интеграционные тесты требуют сервис `redis` из `docker-compose.yml` (`REDIS_HOST`, `REDIS_PORT`).

```bash
docker compose exec -T php ./vendor/bin/phpunit packages/redis/tests
docker compose exec -T php ./vendor/bin/phpstan analyse --memory-limit=1G packages/redis
```

## TLS, ACL, RESP3 и производительность

- **TLS:** схемы `redis://`, `rediss://`, `unix://`, `redis+unix://`; `RedisOptions::fromDsn()`/
  `fromArray()`. Опции `tls`, `tlsCaFile`, `tlsCert`, `tlsKey`, `tlsPassphrase`, `tlsPeerName`,
  `tlsVerifyPeer` (по умолчанию `true`), `tlsVerifyPeerName` (`true`), `tlsMinVersion` (`'1.2'`,
  также `'1.3'`). По умолчанию TLS включён для удалённых хостов и выключен для loopback
  (`localhost`/`127.0.0.0/8`/`::1`/Unix-сокета); явный `tls: false` — документированный dev
  opt-out. Неблокирующий TLS handshake через event loop/таймаут, проверка CA/имени/SNI;
  для Unix-сокета с TLS требуется явный `tlsPeerName`.
- **Аутентификация/ACL:** `AUTH password`, `AUTH username password` (Redis 6+), алиас `auth`
  (строка, `[user, pass]`, map) в опциях/DSN; `NOAUTH`/`WRONGPASS` на `HELLO 3` завершают
  подключение ошибкой (без молчаливого fallback); при отсутствии кредов AUTH не отправляется.
  `RedisOptions::__debugInfo()` скрывает `password`/`tlsPassphrase`.
- **Протокол:** инкрементальный RESP2/RESP3-декодер с состоянием/стеком (без повторного разбора
  буфера с нуля на каждом чанке), поддержка bulk/array/map/set/push/attribute/verbatim/big
  numbers/boolean/null/error; лимит размера ответа `maxResponseBytes` (64 MiB по умолчанию,
  `ResponseTooLargeException`), `HELLO 3` с fallback на RESP2 и предупреждениями handshake
  (`getHandshakeWarnings()`, `getProtocolVersion()`).
- **Rate limit:** `RedisRateLimitStore` использует `EVALSHA` с кешем SHA и fallback на `EVAL`
  при `NOSCRIPT`.
- **Ограничения:** нет Redis Cluster/Sentinel-маршрутизации и ротации сертификатов на лету;
  TLS 1.2/1.3; при `tlsVerifyPeer=false` проверка имени также отключается в SSL-контексте
  (безопасные дефолты сохраняются).
