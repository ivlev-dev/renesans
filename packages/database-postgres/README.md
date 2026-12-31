# renesans/database-postgres

> Пакет входит в монорепозиторий Renesans и не публикуется отдельно в Packagist: подключение — через path-репозиторий `packages/*` корневого `composer.json` (см. [README](../../README.md)) или git-тег монорепозитория `v0.1.0`.

Асинхронный драйвер PostgreSQL для `renesans/database`: wire-протокол v3, аутентификация SCRAM-SHA-256 / MD5 / cleartext, extended query protocol с типизацией параметров и декодированием результатов, транзакции и вложенные savepoints.

## Установка

Пакет не публикуется в Packagist: подключите его через path-репозиторий к клону монорепозитория (`/path/to/renesans` замените на фактический путь). Во внешнем проекте скопируйте блок `repositories` из корневого [`composer.json`](../../composer.json) (там полная карта `options.versions` для линии `0.1.0`) и замените `url` на `/path/to/renesans/packages/*`, либо настройте репозиторий и установите пакет командами:

```bash
composer config repositories.renesans '{"type":"path","url":"/path/to/renesans/packages/*","options":{"symlink":true,"versions":{"renesans/database-postgres":"0.1.0"}}}'
composer require renesans/database-postgres:^0.1.0
```

Для транзитивных `renesans/*` добавьте их версии (`0.1.0`) в `options.versions`. Внутри монорепозитория пакет уже подключён.

## Быстрый старт

```php
<?php

declare(strict_types=1);

use Renesans\Coroutine\Future;
use Renesans\Database\ConnectionOptions;
use Renesans\Database\Postgres\PostgresDriver;
use Renesans\EventLoop\Loop;
use function Renesans\Coroutine\async;

$options = new ConnectionOptions(
    'pgsql',
    host: 'postgres',
    port: 5432,
    database: 'renesans',
    username: 'renesans',
    password: 'renesans',
    options: [
        'connect_timeout' => 2.0,
        'request_timeout' => 5.0,
        'application_name' => 'my-app',
    ],
);

$future = async(static function () use ($options): int {
    $connection = (new PostgresDriver())->connect($options);

    try {
        $result = $connection->query(
            'SELECT ?::int AS id, ?::text AS name, ?::jsonb AS meta',
            [7, 'Alice', '{"tags":["a","b"]}'],
        );
        $row = $result->first();
        echo $row['name'] . ' ' . json_encode($row['meta']) . "\n";

        $connection->execute('CREATE TEMP TABLE items (id serial PRIMARY KEY, title text)');
        $connection->transaction(static function ($tx): void {
            $tx->execute('INSERT INTO items (title) VALUES (?) RETURNING id', ['first']);
        });

        return (int) $connection->query('SELECT count(*)::int AS c FROM items')->scalar();
    } finally {
        $connection->close();
    }
});

Loop::run();
echo $future->await() . "\n";
```

## Классы

- [`PostgresDriver`](src/PostgresDriver.php) — `DriverInterface`, `getName()` → `'pgsql'`. `connect(ConnectionOptions $options, ?EventLoop $loop = null)` **обязательно вызывает внутри корутины** (вне корутины — `LogicException`). Использует неблокирующий `stream_socket_client` и `Io` поверх event loop.
- [`PostgresConnection`](src/PostgresConnection.php) — `ConnectionInterface`: `query()`, `execute()`, `transaction()`, `beginTransaction()`, `commit()`, `rollBack()`, `inTransaction()`, `lastInsertId()` (всегда `null`), `isClosed()`, `close()`, `getDriverName()` (`'pgsql'`). Имеется `PostgresConnection::open($stream, EventLoop $loop, string $user, string $password, string $database, string $applicationName, float $requestTimeout)` (низкоуровневый конструктор над готовым потоком). Операции сериализуются мьютексом внутри соединения, так что несколько корутин могут безопасно использовать одно соединение.

## Опции `ConnectionOptions`

| Опция | По умолчанию | Описание |
|-------|--------------|----------|
| `host` / `options['host']` | `127.0.0.1` | Хост или путь к каталогу Unix-сокета (начинается с `/`). |
| `port` | `5432` | Порт. |
| `database` | — | Обязательна, иначе `ConnectionException`. |
| `username` / `options['user']` | — | Обязателен, иначе `ConnectionException`. |
| `password` | `''` | Пароль. |
| `options['socket']` | — | Путь к Unix-сокету (`unix://`), имеет приоритет над host/port. |
| `options['sslmode']` | `verify-full` для удалённых хостов; `disable` для `localhost`/`127.0.0.0/8`/`::1`/Unix-сокета | `disable`, `allow`, `prefer`, `require`, `verify-ca`, `verify-full`. Если `sslmode` не задан, для удалённых хостов включается TLS с проверкой цепочки и имени (`verify-full`), а для loopback/Unix-сокета остаётся plaintext для локальной разработки. Явный `sslmode=disable` или `allowInsecure=true` (`allow_insecure=true`) — документированный dev opt-out. Без `sslrootcert` проверка не отключается: используется системное хранилище CA.  `require` шифрует без проверки сертификата, `verify-ca` проверяет цепочку, `verify-full` дополнительно проверяет имя хоста. `allow`/`prefer` запрашивают TLS и откатываются на plaintext, только если сервер ответил `N` на SSLRequest; ошибка TLS-рукопожатия не приводит к тихому downgrade. Неизвестное значение — `ConnectionException`. |
| `options['allowInsecure']` (алиас `allow_insecure`) | `false` | Явный dev opt-out: при отсутствии `sslmode` разрешает plaintext для удалённого хоста. Некорректное/конфликтующее значение — `ConnectionException`. |
| `options['sslrootcert']` (алиас `ssl_ca`) | системные CA | Путь к читаемому PEM-файлу CA для `verify-ca`/`verify-full`. |
| `options['sslcert']` (алиас `ssl_cert`) | — | Путь к клиентскому сертификату для mTLS. |
| `options['sslkey']` (алиас `ssl_key`) | — | Путь к приватному ключу клиента; требует `sslcert`. |
| `options['sslpassword']` (алиас `ssl_passphrase`) | — | Пароль к приватному ключу клиента. |
| `options['ssl_peer_name']` | хост (или `localhost` для Unix-сокета) | Ожидаемое имя сервера для `verify-full` и SNI. |
| `options['connect_timeout']` | `5.0` | Положительное число (int/float/числовая строка), сек. |
| `options['request_timeout']` | `30.0` | Положительное число, сек. При истечении соединение закрывается. |
| `options['application_name']` | `''` | Передаётся в startup-сообщении. |
| `options['statement_cache_size']` | `128` | Размер LRU-кеша именованных prepared statements; `0` отключает кеш (используются безымянные Parse/Bind). Отрицательное или нецелое значение — `ConnectionException`. |

## Поведение

- Протокол v3: startup с `client_encoding=UTF8`, Simple Query при отсутствии параметров (поддерживает несколько statements в одном запросе и пустой запрос), Extended Query при наличии параметров. Плейсхолдеры `?` и `:name` компилируются в `$1`, `$2`, ….
- TLS: при `sslmode` не `disable` отправляется PostgreSQL SSLRequest (`80877103`), читается ответ `S`/`N`; при `S` выполняется TLS 1.2+/1.3 handshake через `stream_socket_enable_crypto` с проверкой сертификата/имени согласно режиму. Для Unix-сокетов TLS также доступен (имя по умолчанию `localhost`).
- Prepared statements: параметризованные запросы используют именованные statements (`Parse` с уникальным именем, `Bind`/`DescribePortal`/`Execute`/`Sync`). Имя переиспользуется при совпадении скомпилированного SQL; при переполнении LRU-кеша самое старое выражение закрывается сообщением `Close` в том же pipeline. При ошибке Parse выражение удаляется из кеша; при `0A000` (`cached plan must not change result type`) и `26000` вне транзакции старое выражение закрывается, запрос один раз повторяется с новым `Parse`; при `close()` оставшиеся выражения закрываются перед `Terminate`.
- Кодирование параметров: `null`, `bool` (`t`/`f`), `int`, `float` (включая `NAN`/`INF`), `string`, `Stringable`, `DateTimeInterface` (ISO с микросекундами и смещением), массивы PostgreSQL (`{...}`). Неподдерживаемые объекты — `InvalidArgumentException`.
- Декодирование по OID: `bool`, целые (`int2/int4/int8`), `float4/float8`, `bytea` (`\x...` и escape), `json`/`jsonb` → массивы PHP, `numeric` и прочие типы остаются строками, `NULL` → `null`.
- `execute()` и `query()` эквивалентны. `affectedRows()` берётся из command tag (`INSERT 0 N`, `UPDATE N`, `DELETE N`, `SELECT N`, `MERGE N`; для `CREATE TABLE` и т.п. — `0`).
- Транзакции: вложенный `beginTransaction()` создаёт `SAVEPOINT sp_<depth>`, `commit()` освобождает savepoint, `rollBack()` откатывает к нему и освобождает. `commit()`/`rollBack()` без активной транзакции — no-op. `transaction($callback)` коммитит при успехе, откатывает при исключении и пробрасывает его.
- Маппинг ошибок: SQLSTATE `23505` → `UniqueConstraintViolationException`, `23503` → `ForeignKeyConstraintViolationException`, `40001`/`40P01` → `DeadlockException`, остальные → `QueryException` с SQLSTATE и текстом/деталью. Ошибка протокола/сети/таймаут — `ConnectionException`; при таймауте запроса соединение закрывается.
- `close()` идемпотентен, отправляет `Close` для подготовленных выражений, `Terminate` и закрывает поток; после закрытия операции дают `ConnectionException`.

## Интеграция

Реализует контракты [`renesans/database`](../database/README.md), используется через `ConnectionPool`, ORM и миграции. Для запуска из синхронного кода оберните подключение и запросы в `Renesans\Coroutine\async()` + `Loop::run()` или `Renesans\Database\CoroutineRunner::run()`.

## Тесты

```bash
make test ARGS="--testsuite=DatabasePostgres"
docker compose exec -T php ./vendor/bin/phpunit packages/database-postgres/tests
```

Интеграционные тесты подключаются к сервису `postgres` (`POSTGRES_HOST`/`POSTGRES_PORT`/`POSTGRES_DB`/`POSTGRES_USER`/`POSTGRES_PASSWORD`, по умолчанию `postgres:5432`, `renesans`/`renesans`/`renesans`); при недоступности сервера они пропускаются. Протокольные тесты TLS и prepared statements (включая LRU/вытеснение) работают без сервера на `stream_socket_pair`; для проверки TLS с реальной БД задайте `sslmode` и при необходимости `sslrootcert`/`sslcert`/`sslkey` в опциях подключения.
