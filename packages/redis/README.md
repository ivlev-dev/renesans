# renesans/redis

> Пакет входит в монорепозиторий Renesans и не публикуется отдельно в Packagist: подключение — через path-репозиторий `packages/*` корневого `composer.json` (см. [README](../../README.md)) или git-тег монорепозитория `v0.1.0`.

Корутиновый Redis-клиент с RESP3-кодеком, пулом соединений, pipeline, транзакциями `MULTI/EXEC` и pub/sub.

Пространство имён: `Renesans\Redis`.

## Установка

Пакет не публикуется в Packagist: подключите его через path-репозиторий к клону монорепозитория (`/path/to/renesans` замените на фактический путь). Во внешнем проекте скопируйте блок `repositories` из корневого [`composer.json`](../../composer.json) (там полная карта `options.versions` для линии `0.1.0`) и замените `url` на `/path/to/renesans/packages/*`, либо настройте репозиторий и установите пакет командами:

```bash
composer config repositories.renesans '{"type":"path","url":"/path/to/renesans/packages/*","options":{"symlink":true,"versions":{"renesans/redis":"0.1.0"}}}'
composer require renesans/redis:^0.1.0
```

Для транзитивных `renesans/*` добавьте их версии (`0.1.0`) в `options.versions`. Внутри монорепозитория пакет уже подключён.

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
  - sorted set: `zadd(string $key, array $membersScores)` (устаревший массив `score => member` с целочисленными score или список пар `[score, member]`), `zaddPairs(string $key, list<array{0: int|float, 1: string}>)`, `zaddMembers(string $key, array<string, int|float> $memberScores)` (member => score, безопасно для дробных score), `zrange(string $key, int $start, int $stop, bool $withScores = false)`;
  - прочее: `publish()`, `eval(string $script, array $keys = [], array $args = [])`, `pipeline(array $commands)`, `multi(callable $callback)`, `subscribe(array $channels, callable $callback, array $patterns = [])`, `close()`, `getPool()`;
  - `command(string $name, mixed ...$args): mixed` — произвольная команда (результат в виде PHP-значений RESP: string, int, ?string, array и т.д.).
- [`RedisConnection`](src/RedisConnection.php) — соединение: `RedisConnection::connect(RedisOptions $options, ?EventLoop $loop = null)`, `command()`, `pipeline()`, `multi()`, `subscribe(array $channels, callable $callback, array $patterns = [])`, `close()`, `isClosed()`, `isSubscribed()`, `getProtocolVersion()`, `getHandshakeWarnings()`. При handshake отправляет `AUTH` (если заданы креды), `HELLO 3` (при ошибке — fallback на RESP2 с записью предупреждения в `handshakeWarnings`), `SELECT` для ненулевой БД, `CLIENT SETNAME` (ошибка не рвёт подключение, но попадает в `handshakeWarnings`). Ответы читаются инкрементальным `RespDecoder` по мере поступления TCP-чанков; размер одного ответа ограничен `maxResponseBytes`, при превышении соединение закрывается с `ConnectionException`.
- [`RedisPool`](src/RedisPool.php) — пул: `acquire()`, `release(RedisConnection)`, `withConnection(callable)`, `stats()` (`created`, `idle`, `active`, `waiting`, `closed`), `close()`, `isClosed()`, `getOptions()`.
- [`RedisTransaction`](src/RedisTransaction.php) — `queue(string $name, mixed ...$args)`, `commands()`, `isEmpty()`. Callback получает объект транзакции; при исключении в callback отправляется `DISCARD`.

## Конфигурация

[`RedisOptions`](src/RedisOptions.php): `host` (`127.0.0.1`), `port` (`6379`), `password` (`null`), `username` (`null`), `database` (`0`), `connectTimeout` (`5.0`), `commandTimeout` (`30.0`), `subscribeReconnectTimeout` (`30.0`, максимальное время попыток reconnect в режиме подписки), `subscribeReconnectInitialDelay` (`0.1`, начальная задержка backoff), `subscribeReconnectMaxDelay` (`2.0`, максимальная задержка backoff), `clientName` (`renesans-redis`), `maxResponseBytes` (`67108864`, 64 MiB), а также TLS-параметры:

- `tls` (`true` для удалённых хостов, `false` для `localhost`/`127.0.0.0/8`/`::1`/Unix-сокета) — TLS 1.2+/1.3 с проверкой цепочки и имени. Для loopback по умолчанию plaintext; для удалённого хоста TLS включается автоматически. Явное `tls: false` (или `tls=false` в DSN/массиве) — документированный dev opt-in для plaintext-подключения;
- `tlsCaFile` (`null`) — путь к CA-сертификату (PEM); для self-signed/корпоративного CA;
- `tlsCert` / `tlsKey` (`null`) — клиентский сертификат и приватный ключ (mTLS); ключ требует сертификат;
- `tlsPassphrase` (`null`) — пароль приватного ключа; требует клиентский сертификат;
- `tlsPeerName` (`null`) — ожидаемое имя узла (SNI/проверка имени); по умолчанию берётся из `host`;
- `tlsVerifyPeer` (`true`) и `tlsVerifyPeerName` (`true`) — безопасные дефолты проверки цепочки и имени;
- `tlsMinVersion` (`1.2`) — `1.2` или `1.3`.

`auth` — необязательный алиас для `password`: строка или `[username, password]` / `['username' => ..., 'password' => ...]`. Пароль и `tlsPassphrase` не выводятся в `var_dump`/`print_r` (`__debugInfo` возвращает `[redacted]`).

Таймауты — конечные положительные числа, `maxResponseBytes` — положительное целое. Есть фабрики:

- `RedisOptions::fromArray(array)` — ключи `host`, `port`, `password`, `username`, `auth`, `database`, `connect_timeout`, `command_timeout`, `subscribe_reconnect_timeout`, `subscribe_reconnect_initial_delay`, `subscribe_reconnect_max_delay`, `client_name`, `max_response_bytes`, `tls`/`ssl`, `tls_ca_file`/`ca`, `tls_cert`, `tls_key`, `tls_passphrase`, `tls_peer_name`, `tls_verify_peer`, `tls_verify_peer_name`, `tls_min_version`. Если `tls`/`ssl` не заданы, TLS включается для удалённого хоста (или при наличии TLS-опций) и выключается для loopback; явное `tls => false` с TLS-опциями отклоняется.
- `RedisOptions::fromDsn('rediss://user:pass@redis.example:6380/3?tls_ca_file=%2Fetc%2Fssl%2Fca.pem&tls_peer_name=redis.internal', [...overrides])` — схемы `redis://` (TLS по умолчанию для удалённого хоста) и `rediss://` (TLS принудительно), `redis+unix:///path/to.sock?db=2` для Unix-сокета. Поддерживаются percent-encoding кредов/путей, `db`/`database`, `auth`, `tls*`, таймауты, `subscribe_reconnect_*`, `client_name`, `max_response_bytes`. Неизвестные и конфликтующие параметры отклоняются; пароль никогда не попадает в текст исключений.

### TLS

```php
$options = new RedisOptions(
    host: 'redis.internal',
    port: 6380,
    username: 'app',
    password: getenv('REDIS_PASSWORD') ?: null,
    tls: true,
    tlsCaFile: '/etc/ssl/certs/redis-ca.pem',
    tlsPeerName: 'redis.internal',      // SNI + verify_peer_name
    tlsMinVersion: '1.2',               // или '1.3'
    // mTLS при необходимости:
    // tlsCert: '/etc/ssl/redis-client.crt',
    // tlsKey: '/etc/ssl/redis-client.key',
    // tlsPassphrase: getenv('REDIS_KEY_PASSPHRASE') ?: null,
);

$client = new RedisClient($options);
```

TLS включается неблокирующим `stream_socket_enable_crypto()` с ожиданием через event loop и ограничением по `connectTimeout`. При ошибках handshake/проверки сертификата бросается `TlsException` (наследник `ConnectionException`) с понятным сообщением; истёкший таймаут handshake также оборачивается в `TlsException`. Для TLS поверх Unix-сокета требуется явный `tlsPeerName`. Для TLS нужен `ext-openssl`.

### Аутентификация и ACL

- Без `username`: отправляется `AUTH <password>` (поддерживается `requirepass` в Docker compose и обычный пароль Redis).
- С `username`: отправляется `AUTH <username> <password>` (ACL Redis 6+; для `nopass`-пользователя допускается пустой пароль).
- Затем выполняется `HELLO 3`; при ошибке команды (старый Redis) соединение откатывается на RESP2, а предупреждение пишется в `getHandshakeWarnings()`.
- `auth` можно передать вместо `password` (см. выше). Креды не логируются и не попадают в сообщения исключений.

[`RedisPoolOptions`](src/RedisPoolOptions.php): `maxConnections` (`10`), `minConnections` (`0`, проверяется, но предварительное создание не выполняется), `maxIdle` (`10`), `idleTimeout` (`60.0`), `acquireTimeout` (`5.0`). `maxConnections >= 1`, `minConnections <= maxConnections`, `acquireTimeout > 0`.

## Особенности

- `pipeline()` возвращает список результатов в порядке команд; ошибки Redis внутри pipeline не бросаются, а возвращаются элементами-исключениями `CommandException`. В `multi()` ошибки выполнения также возвращаются элементами результата, ошибка самой команды `MULTI`/`EXEC` поднимается.
- `RespEncoder` кодирует команды и pipeline-списки; `RespDecoder` поддерживает инкрементальное декодирование RESP2/RESP3 (включая bulk, arrays, maps/sets, push, attributes, verbatim, big numbers, doubles, booleans) без повторного разбора уже завершённых элементов при чанковании ответа и ограничивает размер одного ответа `maxResponseBytes`.
- Ошибки команд (`-ERR ...`) в обычных вызовах превращаются в `CommandException` с полем `errorType` (например, `ERR`, `WRONGTYPE`).
- `subscribe()` берёт отдельное соединение из пула, после завершения закрывает его и возвращает в пул (закрытое соединение удаляется из пула). Callback получает `($channel, $message)` (для `pmessage` — конкретный канал и сообщение); возврат `false` прекращает подписку. Третий аргумент `$patterns` регистрирует шаблоны через `PSUBSCRIBE`. Режим подписки не применяет `commandTimeout` к ожиданию сообщений: подписка не завершается по тишине и ждёт сообщений, возврата `false` из callback, закрытия соединения или отмены корутины. При обрыве или ошибке чтения в цикле подписки выполняется reconnect с экспоненциальным ограниченным backoff (`subscribeReconnectInitialDelay` → `subscribeReconnectMaxDelay`) и повторной отправкой `SUBSCRIBE`/`PSUBSCRIBE` для всех каналов и шаблонов; доставка сообщений продолжается. Если переподключиться не удалось за `subscribeReconnectTimeout`, подписка завершается `ConnectionException`; явное закрытие соединения, отмена корутины и возврат `false` из callback завершают подписку без reconnect.
- `withConnection()` при `ConnectionException`, закрытом или переведённом в subscribe-режим соединении закрывает его перед возвратом в пул; иначе соединение возвращается в idle-пул.
- При исчерпании `maxConnections` `acquire()` ждёт освобождения соединения до `acquireTimeout`, затем бросает `PoolTimeoutException`.
- Исключения: `RedisException` (базовое), `CommandException`, `ConnectionException`, `TimeoutException`, `PoolTimeoutException`, `CoroutineRequiredException` (наследник `LogicException`).

## Тесты

Юнит-тесты опций/DSN, TLS-конфига и тесты с локальным fake RESP/TLS-сервером (AUTH/ACL, TLS handshake, self-signed отказ, hostname mismatch, Unix-сокет) не требуют внешнего Redis:

```bash
php vendor/bin/phpunit packages/redis/tests
```

Интеграционные тесты требуют сервис `redis` из `docker-compose.yml` (`REDIS_HOST`, `REDIS_PORT`, `REDIS_PASSWORD`); если сервер недоступен, они помечаются как skipped, а не падают.

```bash
docker compose exec -T php ./vendor/bin/phpunit packages/redis/tests
# или из корня
make test ARGS="--testsuite=Redis"
```

## Ограничения

- Поддерживаются только TLS 1.2 и 1.3 (TLS 1.0/1.1 и SSL отключены); для TLS нужен `ext-openssl`.
- `CLIENT SETNAME`/`HELLO 3` при ошибке не рвут соединение, а попадают в `getHandshakeWarnings()`; `AUTH`/`SELECT` при ошибке прерывают подключение `ConnectionException`.
- Нет Sentinel/Cluster-маршрутизации, автоматического переподключения обычных команд (кроме пула) и ротации клиентских сертификатов «на лету» — сертификаты читаются при установке соединения. В режиме подписки reconnect выполняется с backoff и ограничением `subscribeReconnectTimeout`.
- Неподдерживаемые команды ACL/управления пользователями можно отправлять через `command()`, но клиент не управляет ACL-правами.
