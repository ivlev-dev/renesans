# renesans/database-postgres

Асинхронный драйвер PostgreSQL для `renesans/database`: wire-протокол v3, аутентификация SCRAM-SHA-256 / MD5 / cleartext, extended query protocol с типизацией параметров и декодированием результатов, транзакции и вложенные savepoints.

## Установка

```bash
composer require renesans/database-postgres
```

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
| `options['sslmode']` | `disable` | Поддерживается только `disable` (или пустая строка); любые другие значения (`require`, `verify-full` и т.п.) — `ConnectionException`. |
| `options['connect_timeout']` | `5.0` | Положительное число (int/float/числовая строка), сек. |
| `options['request_timeout']` | `30.0` | Положительное число, сек. При истечении соединение закрывается. |
| `options['application_name']` | `''` | Передаётся в startup-сообщении. |

## Поведение

- Протокол v3: startup с `client_encoding=UTF8`, Simple Query при отсутствии параметров (поддерживает несколько statements в одном запросе и пустой запрос), Extended Query (`Parse`/`Bind`/`Describe`/`Execute`/`Sync`) при наличии параметров. Плейсхолдеры `?` и `:name` компилируются в `$1`, `$2`, ….
- Кодирование параметров: `null`, `bool` (`t`/`f`), `int`, `float` (включая `NAN`/`INF`), `string`, `Stringable`, `DateTimeInterface` (ISO с микросекундами и смещением), массивы PostgreSQL (`{...}`). Неподдерживаемые объекты — `InvalidArgumentException`.
- Декодирование по OID: `bool`, целые (`int2/int4/int8`), `float4/float8`, `bytea` (`\x...` и escape), `json`/`jsonb` → массивы PHP, `numeric` и прочие типы остаются строками, `NULL` → `null`.
- `execute()` и `query()` эквивалентны. `affectedRows()` берётся из command tag (`INSERT 0 N`, `UPDATE N`, `DELETE N`, `SELECT N`, `MERGE N`; для `CREATE TABLE` и т.п. — `0`).
- Транзакции: вложенный `beginTransaction()` создаёт `SAVEPOINT sp_<depth>`, `commit()` освобождает savepoint, `rollBack()` откатывает к нему и освобождает. `commit()`/`rollBack()` без активной транзакции — no-op. `transaction($callback)` коммитит при успехе, откатывает при исключении и пробрасывает его.
- Маппинг ошибок: SQLSTATE `23505` → `UniqueConstraintViolationException`, `23503` → `ForeignKeyConstraintViolationException`, `40001`/`40P01` → `DeadlockException`, остальные → `QueryException` с SQLSTATE и текстом/деталью. Ошибка протокола/сети/таймаут — `ConnectionException`; при таймауте запроса соединение закрывается.
- `close()` идемпотентен, отправляет Terminate и закрывает поток; после закрытия операции дают `ConnectionException`.

## Интеграция

Реализует контракты [`renesans/database`](../database/README.md), используется через `ConnectionPool`, ORM и миграции. Для запуска из синхронного кода оберните подключение и запросы в `Renesans\Coroutine\async()` + `Loop::run()` или `Renesans\Database\CoroutineRunner::run()`.

## Тесты

```bash
make test ARGS="--testsuite=DatabasePostgres"
docker compose exec -T php ./vendor/bin/phpunit packages/database-postgres/tests
```

Интеграционные тесты подключаются к сервису `postgres` (`POSTGRES_HOST`/`POSTGRES_PORT`/`POSTGRES_DB`/`POSTGRES_USER`/`POSTGRES_PASSWORD`, по умолчанию `postgres:5432`, `renesans`/`renesans`/`renesans`); при недоступности сервера они пропускаются.
