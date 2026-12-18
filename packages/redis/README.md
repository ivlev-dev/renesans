# renesans/redis

Корутиновый Redis-клиент с RESP3-кодеком, пулом соединений, pipeline, транзакциями `MULTI/EXEC` и pub/sub.

Пространство имён: `Renesans\Redis`.

## Установка

```bash
composer require renesans/redis
```

## Быстрый старт

Все операции требуют выполнения внутри корутины; вне корутины бросается `CoroutineRequiredException`.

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

    $transaction = $client->multi(static function ($tx): void {
        $tx->queue('SET', 'tx:key', '1');
        $tx->queue('INCR', 'tx:key');
    });

    $client->close();
});

Loop::run();
```

## Ключевые классы

- [`RedisClient`](src/RedisClient.php) — фасад поверх пула. Конструктор: `(RedisOptions|RedisPool $target, ?RedisPoolOptions $poolOptions = null, ?EventLoop $loop = null)`. Помимо команд имеет типизированные хелперы:
  - строки/счётчики: `ping()`, `get()`, `set(string $key, mixed $value, ?int $ttlSeconds = null)`, `setex()`, `del(...$keys)`, `exists(...$keys)`, `expire()`, `ttl()`, `incr($key, $by = 1)`, `decr($key, $by = 1)`;
  - хэши: `hget`, `hset(string $key, array $fields)`, `hmget`, `hgetall`, `hdel`;
  - списки: `lpush`, `rpush`, `lpop($key, ?int $count = null)`, `rpop`, `lrange`;
  - множества: `sadd`, `srem`, `smembers`;
  - sorted set: `zadd(string $key, array $membersScores)` (массив `score => member`), `zrange(string $key, int $start, int $stop, bool $withScores = false)`;
  - прочее: `publish()`, `eval(string $script, array $keys = [], array $args = [])`, `pipeline(array $commands)`, `multi(callable $callback)`, `subscribe(array $channels, callable $callback)`, `close()`, `getPool()`;
  - `command(string $name, mixed ...$args): mixed` — произвольная команда (результат в виде PHP-значений RESP: string, int, ?string, array и т.д.).
- [`RedisConnection`](src/RedisConnection.php) — соединение: `RedisConnection::connect(RedisOptions $options, ?EventLoop $loop = null)`, `command()`, `pipeline()`, `multi()`, `subscribe()`, `close()`, `isClosed()`, `isSubscribed()`. При handshake отправляет `AUTH` (если заданы креды), `HELLO 3` (ошибка игнорируется, fallback на RESP2), `SELECT` для ненулевой БД, `CLIENT SETNAME`.
- [`RedisPool`](src/RedisPool.php) — пул: `acquire()`, `release(RedisConnection)`, `withConnection(callable)`, `stats()` (`created`, `idle`, `active`, `waiting`, `closed`), `close()`, `isClosed()`, `getOptions()`.
- [`RedisTransaction`](src/RedisTransaction.php) — `queue(string $name, mixed ...$args)`, `commands()`, `isEmpty()`. Callback получает объект транзакции; при исключении в callback отправляется `DISCARD`.

## Конфигурация

[`RedisOptions`](src/RedisOptions.php): `host` (`127.0.0.1`), `port` (`6379`), `password` (`null`), `username` (`null`), `database` (`0`), `connectTimeout` (`5.0`), `commandTimeout` (`30.0`), `clientName` (`renesans-redis`). Таймауты — конечные положительные числа. Есть фабрика `RedisOptions::fromArray(array)` с ключами `host`, `port`, `password`, `username`, `database`, `connect_timeout`, `command_timeout`, `client_name`.

[`RedisPoolOptions`](src/RedisPoolOptions.php): `maxConnections` (`10`), `minConnections` (`0`, проверяется, но предварительное создание не выполняется), `maxIdle` (`10`), `idleTimeout` (`60.0`), `acquireTimeout` (`5.0`). `maxConnections >= 1`, `minConnections <= maxConnections`, `acquireTimeout > 0`.

## Особенности

- `pipeline()` возвращает список результатов в порядке команд; ошибки Redis внутри pipeline не бросаются, а возвращаются элементами-исключениями `CommandException`. В `multi()` ошибки выполнения также возвращаются элементами результата, ошибка самой команды `MULTI`/`EXEC` поднимается.
- Ошибки команд (`-ERR ...`) в обычных вызовах превращаются в `CommandException` с полем `errorType` (например, `ERR`, `WRONGTYPE`).
- `subscribe()` берёт отдельное соединение из пула, после завершения закрывает его и возвращает в пул (закрытое соединение удаляется из пула). Callback получает `($channel, $message)`; возврат `false` прекращает подписку. По `commandTimeout` без сообщений подписка завершается с `TimeoutException`.
- `withConnection()` при `ConnectionException`, закрытом или переведённом в subscribe-режим соединении закрывает его перед возвратом в пул; иначе соединение возвращается в idle-пул.
- При исчерпании `maxConnections` `acquire()` ждёт освобождения соединения до `acquireTimeout`, затем бросает `PoolTimeoutException`.
- Исключения: `RedisException` (базовое), `CommandException`, `ConnectionException`, `TimeoutException`, `PoolTimeoutException`, `CoroutineRequiredException` (наследник `LogicException`).

## Тесты

Интеграционные тесты требуют сервис `redis` из `docker-compose.yml` (`REDIS_HOST`, `REDIS_PORT`).

```bash
docker compose exec -T php ./vendor/bin/phpunit packages/redis/tests
# или из корня
make test ARGS="--testsuite=Redis"
```
