# renesans/database-mysql

Асинхронный драйвер MySQL для `renesans/database`: собственный wire-протокол (handshake v10), аутентификация `mysql_native_password` и `caching_sha2_password`, `COM_QUERY` и prepared statements, декодирование типов, транзакции и savepoints.

## Установка

```bash
composer require renesans/database-mysql
```

## Быстрый старт

```php
<?php

declare(strict_types=1);

use Renesans\Database\ConnectionOptions;
use Renesans\Database\CoroutineRunner;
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
    ],
);

CoroutineRunner::run(static function () use ($options): void {
    $connection = (new MysqlDriver())->connect($options);

    try {
        $result = $connection->query('SELECT :id AS id, :name AS name', ['id' => 7, 'name' => 'Alice']);
        echo $result->rows()[0]['name'] . "\n";

        $connection->execute('CREATE TEMPORARY TABLE items (id INT AUTO_INCREMENT PRIMARY KEY, title VARCHAR(64))');
        $insert = $connection->execute('INSERT INTO items (title) VALUES (?)', ['first']);
        echo $insert->lastInsertId() . "\n";

        $connection->transaction(static function ($tx): void {
            $tx->execute('INSERT INTO items (title) VALUES (?)', ['second']);
        });

        $count = $connection->query('SELECT COUNT(*) AS c FROM items')->scalar();
        echo $count . "\n";
    } finally {
        $connection->close();
    }
});
```

В одном запросе используются либо позиционные (`?`), либо именованные (`:name`) заполнители — смешивать их нельзя.

## Классы

- [`MysqlDriver`](src/MysqlDriver.php) — реализует `DriverInterface`, `getName()` → `'mysql'`. `connect(ConnectionOptions $options, ?EventLoop $loop = null)` оборачивает подключение в `CoroutineRunner::run()`, поэтому вне корутины сам прокручивает цикл (если цикл уже запущен вне корутины — `LogicException`).
- [`MysqlConnection`](src/MysqlConnection.php) — реализует `ConnectionInterface`: `query()`, `execute()`, `transaction()`, `beginTransaction()`, `commit()`, `rollBack()`, `inTransaction()`, `lastInsertId()`, `isClosed()`, `close()`, `getDriverName()` (`'mysql'`). Прямые операции с соединением требуют корутину. Также есть статическая фабрика `MysqlConnection::connect(ConnectionOptions $options, ?EventLoop $loop = null): self`.

## Опции `ConnectionOptions`

| Опция | По умолчанию | Описание |
|-------|--------------|----------|
| `host` | `127.0.0.1` | Хост TCP. |
| `port` | `3306` | Порт TCP. |
| `database`, `username`/`user`, `password` | — | Учётные данные; `username` берётся из поля, иначе из `options['user']`. |
| `options['socket']` | — | Путь к Unix-сокету; при задании используется `unix://` вместо TCP. |
| `options['charset']` | `utf8mb4` | `utf8mb4`/`utf8mb4_general_ci`, `utf8`/`utf8mb3`, `latin1`, `ascii`, `binary`; неизвестное значение → `utf8mb4`. |
| `options['connect_timeout']` | `5.0` | Таймаут подключения и handshake, сек. Неположительное → значение по умолчанию. |
| `options['request_timeout']` | `30.0` | Таймаут запроса, сек. Неположительное → значение по умолчанию. |

## Поведение протокола

- `query()` и `execute()` эквивалентны. Без параметров выполняется `COM_QUERY`; с параметрами — `COM_STMT_PREPARE` + `COM_STMT_EXECUTE`. Подготовленные выражения кэшируются по тексту SQL и закрываются при `close()`.
- Поддерживаются параметры `int`, `float`, `string`, `bool`, `null`; неподдерживаемые типы (например, объекты) отклоняются `InvalidArgumentException`. Результаты декодируются в `int`/`string`/`float`/`null` (буферные колонки и JSON — строки; `DECIMAL` — строка).
- Аутентификация: `mysql_native_password`, `caching_sha2_password` (fast auth и full auth через RSA; для full auth нужно расширение `openssl`), переключение плагина через `AuthSwitchRequest`.
- `affectedRows()` и `lastInsertId()` заполняются из OK-пакета; `lastInsertId()` доступен и на соединении. SELECT/`RETURNING`-подобные ответы отдают строки, `affectedRows = 0`.
- Транзакции: `beginTransaction()` при вложенности создаёт `SAVEPOINT sp_<depth>`; `commit()`/`rollBack()` соответствующим образом фиксируют/откатывают savepoint. `transaction($callback)` фиксирует при успехе и откатывает при исключении; в колбэк передаётся `$this`. `commit()`/`rollBack()` без активной транзакции — `QueryException`.
- Ошибки протокола превращаются в `QueryException` с текстом запроса. Коды СУБД маппятся: `1062` → `UniqueConstraintViolationException`, `1451`/`1452` → `ForeignKeyConstraintViolationException`, `1213`/`1205` → `DeadlockException`, остальные → `QueryException`. При превышении `request_timeout` бросается `ConnectionException`.
- `close()` идемпотентен, отправляет `COM_STMT_CLOSE` для подготовленных выражений и `COM_QUIT`; после закрытия запросы дают `ConnectionException`.

## Интеграция

Реализует контракты [`renesans/database`](../database/README.md) и используется через `ConnectionPool`, ORM и миграции. Для подключения из синхронного кода можно использовать `MysqlDriver::connect()` или `Renesans\Database\CoroutineRunner::run()`.

## Тесты

```bash
make test ARGS="--testsuite=DatabaseMysql"
docker compose exec -T php ./vendor/bin/phpunit packages/database-mysql/tests
```

Интеграционные тесты подключаются к сервису `mysql` из `docker-compose.yml` (`MYSQL_HOST` по умолчанию `mysql`, база/пользователь/пароль `renesans`).
