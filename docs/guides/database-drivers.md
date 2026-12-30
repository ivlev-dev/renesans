# Драйверы баз данных: SQLite, PostgreSQL, MySQL

Пакеты: ядро [`renesans/database`](https://github.com/ivlev-dev/renesans/blob/main/packages/database/README.md),
драйверы [`renesans/database-sqlite`](https://github.com/ivlev-dev/renesans/blob/main/packages/database-sqlite/README.md),
[`renesans/database-postgres`](https://github.com/ivlev-dev/renesans/blob/main/packages/database-postgres/README.md),
[`renesans/database-mysql`](https://github.com/ivlev-dev/renesans/blob/main/packages/database-mysql/README.md). Общий гайд по ORM и миграциям —
[База данных, SQLite, миграции и ORM](database.md).

Все драйверы реализуют `ConnectionInterface`/`DriverInterface` и работают через `ConnectionPool`
внутри корутин. PDO не используется: SQLite — worker-процесс на `ext-sqlite3`, PostgreSQL и MySQL —
собственные wire-протоколы поверх неблокирующих сокетов.

## Общий код

```php
<?php

declare(strict_types=1);

use Renesans\Database\ConnectionOptions;
use Renesans\Database\ConnectionPool;
use Renesans\Database\CoroutineRunner;
use Renesans\Database\PoolOptions;
use Renesans\Database\Sqlite\SqliteDriver;

$pool = new ConnectionPool(
    new SqliteDriver(),
    new ConnectionOptions(
        driver: 'sqlite',
        database: __DIR__ . '/storage/database.sqlite',
        options: ['busy_timeout' => 5000, 'journal_mode' => 'WAL'],
    ),
    new PoolOptions(maxConnections: 10, idleTimeout: 60.0, acquireTimeout: 5.0),
);

CoroutineRunner::run(static function () use ($pool): void {
    $pool->execute('CREATE TABLE IF NOT EXISTS users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)');
    $insert = $pool->execute('INSERT INTO users (name) VALUES (:name)', ['name' => 'Alice']);
    $rows = $pool->query('SELECT id, name FROM users WHERE name = ?', ['Alice'])->rows();
    $pool->transaction(static function ($tx): void {
        $tx->execute('INSERT INTO users (name) VALUES (?)', ['Bob']);
    });
});

$pool->close();
```

`ConnectionOptions` (`driver`, `host`, `port`, `database`, `username`, `password`, `options`;
`fromArray()` понимает `user` как алиас `username`). `Result`: `rows()`, `rowCount()`,
`affectedRows()`, `lastInsertId()`, `first()`, `scalar()`, `column()`. Позиционные `?` и именованные
`:name` параметры поддерживаются, но не смешиваются; плейсхолдеры в строках/комментариях/кастах
`::text` игнорируются. `ConnectionPool` лениво создаёт соединения до `maxConnections`, закрывает по
`idleTimeout`/`maxLifetime`, закрепляет соединение за корутиной на транзакцию, поддерживает
savepoint-вложенность. Исключения: `ConnectionException`, `QueryException` (с `getSql()`),
`UniqueConstraintViolationException`, `ForeignKeyConstraintViolationException`, `DeadlockException`,
`PoolTimeoutException`, `CoroutineRequiredException`.

## Сравнение драйверов

| Драйвер | `getName()` | Подключение | Особенности |
|---|---|---|---|
| `SqliteDriver` | `sqlite` | `database` или `options['path']`, по умолчанию `:memory:` | worker-процесс, `proc_open`, `ext-sqlite3`; запросы требуют корутину; `busy_timeout`, `journal_mode` (WAL для файла), `foreign_keys`, `synchronous`; ошибки `database is locked` → `DeadlockException` |
| `PostgresDriver` | `pgsql` | TCP или Unix-сокет (`host`/`options['socket']`), порт 5432 | wire v3, `client_encoding=UTF8`, Simple/Extended Query, LRU prepared statements (`statement_cache_size`, 0 — off), `sslmode` (`disable`/`allow`/`prefer`/`require`/`verify-ca`/`verify-full`; по умолчанию `verify-full` для удалённых хостов и `disable` для loopback/Unix), mTLS (`sslcert`/`sslkey`/`sslpassword`), `connect_timeout`/`request_timeout`, `application_name` |
| `MysqlDriver` | `mysql` | TCP или Unix-сокет (`options['socket']`), порт 3306 | handshake v10, `mysql_native_password` и `caching_sha2_password` (full auth требует `openssl`), `AuthSwitchRequest`, LRU prepared statements, `COM_QUERY`/`COM_STMT_*`, кодировки `utf8mb4`/`utf8`/`latin1`/`ascii`/`binary`, те же TLS-дефолты и mTLS, что у PostgreSQL, `charset` |

### PostgreSQL

```php
use Renesans\Database\ConnectionOptions;
use Renesans\Database\Postgres\PostgresDriver;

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
        'sslmode' => 'prefer',
        'statement_cache_size' => 128,
    ],
);

$connection = (new PostgresDriver())->connect($options); // внутри корутины
```

Параметры: `null`, `bool`, `int`, `float`, `string`, `Stringable`, `DateTimeInterface` (ISO с
микросекундами), массивы PostgreSQL. Декодирование по OID: `bool`, целые, `float4/8`, `bytea`,
`json/jsonb` → массивы PHP; `numeric` и прочие — строки. При ошибке `0A000`/`26000` вне транзакции
prepared statement пересоздаётся с одним повтором. `lastInsertId()` всегда `null` — используйте
`RETURNING`. Ограничения: один активный запрос на соединение (сериализуется мьютексом); нет
COPY/notifications/pipelining; `sslmode` реализован через SSLRequest и TLS-рукопожатие.

### MySQL

```php
use Renesans\Database\ConnectionOptions;
use Renesans\Database\Mysql\MysqlDriver;

$options = new ConnectionOptions(
    'mysql',
    host: 'mysql',
    port: 3306,
    database: 'renesans',
    username: 'renesans',
    password: 'renesans',
    options: [
        'charset' => 'utf8mb4',
        'connect_timeout' => 2.0,
        'request_timeout' => 5.0,
        'sslmode' => 'prefer',
    ],
);

$connection = (new MysqlDriver())->connect($options); // доступно и вне корутины (CoroutineRunner)
```

Параметры: `int`, `float`, `string`, `bool`, `null` (объекты отклоняются
`InvalidArgumentException`). Результаты: `int`/`float`/`string`/`null`; `DECIMAL` и JSON — строки.
`lastInsertId()` и `affectedRows()` — из OK-пакета. `MysqlDriver::connect()` оборачивает подключение
в `CoroutineRunner::run()`. Ограничения: один запрос на соединение; `COM_QUERY` без параметров,
prepared statements — с параметрами; нет `LOAD DATA LOCAL`, multi-statements и compression;
`caching_sha2_password` full auth требует open SSL (RSA-ключ сервера).

### SQLite

`SqliteConnection` требует корутину для всех операций (кроме `close()`); обмен с worker-процессом
идёт через неблокирующие pipes, поэтому event loop не блокируется. Несколько соединений к одному
файлу работают параллельно (WAL), запросы одного соединения сериализуются. Для `:memory:` каждое
соединение пула получает собственную БД — используйте файл или `maxConnections: 1`, если нужен общий
in-memory ресурс. Ограничения: нужен `proc_open` и `ext-sqlite3`; нет пользовательских функций/
расширений SQLite; при `close()` worker завершается (до 500 мс, затем `SIGTERM`).

## Общие ограничения

- Нет PDO/расширений `pdo_pgsql`/`mysqli` — только собственные протоколы; экзотические типы,
  COPY, LISTEN/NOTIFY, MySQL compression/LOAD DATA не реализованы.
- Все операции с пулом/соединениями (кроме SQLite `connect()` и MySQL `connect()`-обёртки) требуют
  корутину; вне её используйте `CoroutineRunner::run()`.
- Пул не выполняет retry запросов; при `ConnectionException`/ошибке протокола соединение
  закрывается и удаляется из пула (не возвращается повторно); `ConnectionPool::close()` закрывает
  и соединения, закреплённые за открытыми транзакциями.
- Таймаут запроса закрывает соединение (`request_timeout`); для долгих миграций/аналитики
  учитывайте это.
- TLS-проверки различаются только режимами `sslmode`; `sslrootcert`/`sslcert`/`sslkey` — файлы,
  читаемые при подключении.
- `statement_cache_size` действует на соединение; при большом количестве разных SQL возможны
  повторные Prepare.

## Тесты

```bash
docker compose exec -T php ./vendor/bin/phpunit packages/database/tests
docker compose exec -T php ./vendor/bin/phpunit packages/database-sqlite/tests
docker compose exec -T php ./vendor/bin/phpunit packages/database-postgres/tests
docker compose exec -T php ./vendor/bin/phpunit packages/database-mysql/tests
```

Интеграционные тесты Postgres/MySQL используют сервисы `postgres`/`mysql` и пропускаются при их
недоступности; протокольные тесты работают на локальных fake-сокетах.

## TLS и подготовленные выражения

- **PostgreSQL:** `sslmode` по умолчанию `verify-full` для удалённых хостов и `disable` для
  `localhost`/`127.0.0.0/8`/`::1`/Unix-сокета; явные режимы `allow`, `prefer`, `require`,
  `verify-ca`, `verify-full`, `disable`. Явный `sslmode=disable` или `allowInsecure=true`
  (`allow_insecure=true`) — документированный dev opt-out для удалённого хоста; неизвестное или
  конфликтующее значение — `ConnectionException`. Корректный `SSLRequest` и отказ от downgrade при
  ошибке handshake. Опции: `sslrootcert`/`ssl_ca`, `sslcert`/`ssl_cert`, `sslkey`/`ssl_key`,
  `sslpassword`/`ssl_passphrase`, `ssl_peer_name`; проверка цепочки/имени/SNI для `verify-*`, без
  `sslrootcert` используется системное хранилище CA.
  Именованные prepared statements (`renesans_stmt_N`) с LRU-кешем (по умолчанию 128,
  `statement_cache_size`, `0` — отключён): повторно используется `Parse`, `Close` при
  вытеснении/закрытии, безопасный retry при `0A000 cached plan must not change result type` и
  `26000` вне транзакции.
- **MySQL:** TLS upgrade (`CLIENT_SSL` + `SSLRequest` + `HandshakeResponse41`), те же `sslmode` и
  дефолты (`verify-full` для удалённых хостов, `disable` для loopback/Unix; явный `disable`/
  `allowInsecure=true` — dev opt-out); `allow/prefer` откатываются на plaintext только если сервер
  не объявил `CLIENT_SSL`, ошибка TLS-handshake не даёт молчаливого downgrade; опции
  CA/сертификата/ключа/пароля/peer_name;
  prepared statements с LRU-кешем (`statement_cache_size`, по умолчанию 128) и `COM_STMT_CLOSE`
  при вытеснении/закрытии/ошибке выполнения.
- **Ограничения:** `Postgres allow`/`prefer` оба сначала запрашивают TLS (порядок попыток libpq
  не воспроизводится); MySQL `prefer/allow` не делают downgrade при ошибке handshake; TLS-файлы
  валидируются при подключении/создании конфигурации; живые интеграционные тесты требуют
  серверов (unit-тесты на `stream_socket_pair`/fake MySQL-сервере проходят).
