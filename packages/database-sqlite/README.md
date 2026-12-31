# renesans/database-sqlite

> Пакет входит в монорепозиторий Renesans и не публикуется отдельно в Packagist: подключение — через path-репозиторий `packages/*` корневого `composer.json` (см. [README](../../README.md)) или git-тег монорепозитория `v0.1.0`.

Корутино-совместимый драйвер SQLite для `renesans/database` без PDO: запросы выполняются в отдельном worker-процессе на `ext-sqlite3`, обмен идёт через неблокирующие pipes, поэтому event loop и таймеры продолжают работать во время запроса.

## Установка

Пакет не публикуется в Packagist: подключите его через path-репозиторий к клону монорепозитория (`/path/to/renesans` замените на фактический путь). Во внешнем проекте скопируйте блок `repositories` из корневого [`composer.json`](../../composer.json) (там полная карта `options.versions` для линии `0.1.0`) и замените `url` на `/path/to/renesans/packages/*`, либо настройте репозиторий и установите пакет командами:

```bash
composer config repositories.renesans '{"type":"path","url":"/path/to/renesans/packages/*","options":{"symlink":true,"versions":{"renesans/database-sqlite":"0.1.0"}}}'
composer require renesans/database-sqlite:^0.1.0
```

Для транзитивных `renesans/*` добавьте их версии (`0.1.0`) в `options.versions`. Внутри монорепозитория пакет уже подключён.

Требуется PHP `^8.6` и расширение `ext-sqlite3` (PDO не используется).

## Быстрый старт

```php
<?php

declare(strict_types=1);

use Renesans\Database\ConnectionOptions;
use Renesans\Database\CoroutineRunner;
use Renesans\Database\Sqlite\SqliteDriver;

$driver = new SqliteDriver();
$connection = $driver->connect(
    new ConnectionOptions('sqlite', database: ':memory:', options: [
        'busy_timeout' => 5000,
        'request_timeout' => 5.0,
    ]),
);

CoroutineRunner::run(static function () use ($connection): void {
    $connection->execute('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)');
    $insert = $connection->execute('INSERT INTO users (name) VALUES (?)', ['Alice']);
    echo $insert->lastInsertId() . "\n";

    $connection->transaction(static function ($tx): void {
        $tx->execute('INSERT INTO users (name) VALUES (:name)', ['name' => 'Bob']);
    });

    $rows = $connection->query('SELECT name FROM users WHERE id > ? ORDER BY id', [0])->column();
    echo implode(', ', $rows) . "\n";
});

$connection->close();
```

## Классы

- [`SqliteDriver`](src/SqliteDriver.php) — `DriverInterface`, `getName()` → `'sqlite'`. `connect()` не требует корутины: создаёт `SqliteConnection` и запускает worker-процесс с `ext-sqlite3`. Валидирует типы опций.
- [`SqliteConnection`](src/SqliteConnection.php) — `ConnectionInterface`: `query()`, `execute()`, `transaction()`, `beginTransaction()`, `commit()`, `rollBack()`, `inTransaction()`, `lastInsertId()`, `isClosed()`, `close()`, `getDriverName()` (`'sqlite'`). Конструктор `new SqliteConnection(array $config, ?EventLoop $loop = null, float $requestTimeout = 30.0)` низкоуровневый; обычно используется через драйвер.

## Опции `ConnectionOptions`

| Опция | По умолчанию | Описание |
|-------|--------------|----------|
| `database` / `options['path']` | `:memory:` | Путь к файлу БД или `:memory:`; пустое значение → `:memory:`. |
| `options['busy_timeout']` | `5000` | `PRAGMA busy_timeout` в мс; целое/числовая строка, ≥ 0. |
| `options['request_timeout']` | `30.0` | Таймаут запроса, сек.; положительное число. |
| `options['journal_mode']` | `'WAL'` для файла, `null` для `:memory:` | `DELETE`/`TRUNCATE`/`PERSIST`/`MEMORY`/`WAL`/`OFF`; `null` — не менять; иное значение → `InvalidArgumentException`. |
| `options['foreign_keys']` | `true` | Включать `PRAGMA foreign_keys`; булево значение (строки `false`/`true` допустимы). |
| `options['synchronous']` | `'NORMAL'` при `journal_mode=WAL`, иначе `null` | `OFF`/`NORMAL`/`FULL`/`EXTRA`/`0`/`1`/`2`/`3`; `null` — не менять; иное значение → `InvalidArgumentException`. |

Неверные типы/значения опций дают `InvalidArgumentException`.

## Поведение

- Поддерживаются позиционные `?` и именованные `:name` параметры; значения `int`, `float`, `string`, `bool` (0/1), `null`. `lastInsertId` возвращается строкой и обновляется на соединении; `affectedRows()` — для DML.
- Несколько SQL-операторов в одном запросе без параметров выполняются через `SQLite3::exec`; для row-returning запросов (`SELECT`/`WITH`/`EXPLAIN`/`PRAGMA`) несколько операторов отклоняются. Файл БД создаётся/используется с правами `0600`, symlink-пути отклоняются.
- `:memory:` база живёт в одном worker; `ConnectionPool` для `:memory:` использует одно физическое соединение на все корутины. Для разделяемой БД между соединениями используйте файл.
- Все запросы и транзакционные операции (`query`, `execute`, `transaction`, `beginTransaction`, `commit`, `rollBack`) требуют корутину, иначе `CoroutineRequiredException`.
- Запросы на одном соединении сериализуются мьютексом (worker обрабатывает один запрос за раз), но несколько соединений к одному файлу работают параллельно в корутинах. Во время запроса event loop не блокируется.
- Транзакции: `BEGIN`, вложенные — `SAVEPOINT sp_<depth>` / `RELEASE` / `ROLLBACK TO`. `transaction($callback)` фиксирует при успехе, откатывает все вложенные уровни при исключении и передаёт в колбэк `$this`.
- Маппинг ошибок: `UNIQUE constraint failed` → `UniqueConstraintViolationException`, `FOREIGN KEY constraint failed` → `ForeignKeyConstraintViolationException`, `database is locked`/`busy` → `DeadlockException`, остальные — `QueryException`. Таймаут запроса — `ConnectionException`.
- `close()` идемпотентен, отправляет worker'у команду завершения, ждёт выхода (до 500 мс), при необходимости посылает `SIGTERM`; деструктор принудительно завершает worker. После закрытия операции дают `ConnectionException`.
- Ошибка протокола, несовпадение `id` ответа, некорректный payload или транспортный сбой помечают соединение закрытым, завершают worker и очищают pipes; последующие операции дают `ConnectionException`, а `ConnectionPool` не возвращает такое соединение в пул.

## Интеграция

Реализует контракты [`renesans/database`](../database/README.md), подходит для `ConnectionPool`, тестов, локального хранения и ORM/миграций. Работает только в окружении с `proc_open` и `ext-sqlite3`.

## Тесты

```bash
make test ARGS="--testsuite=DatabaseSqlite"
docker compose exec -T php ./vendor/bin/phpunit packages/database-sqlite/tests
```
