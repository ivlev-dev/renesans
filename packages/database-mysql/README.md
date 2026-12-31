# renesans/database-mysql

> Пакет входит в монорепозиторий Renesans и не публикуется отдельно в Packagist: подключение — через path-репозиторий `packages/*` корневого `composer.json` (см. [README](../../README.md)) или git-тег монорепозитория `v0.1.0`.

Асинхронный драйвер MySQL для `renesans/database`: собственный wire-протокол (handshake v10), аутентификация `mysql_native_password` и `caching_sha2_password`, `COM_QUERY` и prepared statements, декодирование типов, транзакции и savepoints.

## Установка

Пакет не публикуется в Packagist: подключите его через path-репозиторий к клону монорепозитория (`/path/to/renesans` замените на фактический путь). Во внешнем проекте скопируйте блок `repositories` из корневого [`composer.json`](../../composer.json) (там полная карта `options.versions` для линии `0.1.0`) и замените `url` на `/path/to/renesans/packages/*`, либо настройте репозиторий и установите пакет командами:

```bash
composer config repositories.renesans '{"type":"path","url":"/path/to/renesans/packages/*","options":{"symlink":true,"versions":{"renesans/database-mysql":"0.1.0"}}}'
composer require renesans/database-mysql:^0.1.0
```

Для транзитивных `renesans/*` добавьте их версии (`0.1.0`) в `options.versions`. Внутри монорепозитория пакет уже подключён.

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
| `options['sslmode']` | `verify-full` для удалённых хостов; `disable` для `localhost`/`127.0.0.0/8`/`::1`/Unix-сокета | `disable`, `allow`, `prefer`, `require`, `verify-ca`, `verify-full`. Если `sslmode` не задан, для удалённых хостов включается TLS с проверкой цепочки и имени (`verify-full`), а для loopback/Unix-сокета остаётся plaintext для локальной разработки. Явный `sslmode=disable` или `allowInsecure=true` (`allow_insecure=true`) — документированный dev opt-out. Без `sslrootcert` проверка не отключается: используется системное хранилище CA.  `require` шифрует без проверки сертификата, `verify-ca` проверяет цепочку, `verify-full` дополнительно проверяет имя хоста. `allow`/`prefer` используют TLS, если сервер объявил `CLIENT_SSL`, и откатываются на plaintext, если сервер его не поддерживает; ошибка TLS-рукопожатия не приводит к тихому downgrade. Неизвестное значение — `ConnectionException`. |
| `options['allowInsecure']` (алиас `allow_insecure`) | `false` | Явный dev opt-out: при отсутствии `sslmode` разрешает plaintext для удалённого хоста. Некорректное/конфликтующее значение — `ConnectionException`. |
| `options['sslrootcert']` (алиасы `ssl_ca`, `ssl-ca`) | системные CA | Путь к читаемому PEM-файлу CA для `verify-ca`/`verify-full`. |
| `options['sslcert']` (алиасы `ssl_cert`, `ssl-cert`) | — | Путь к клиентскому сертификату для mTLS. |
| `options['sslkey']` (алиасы `ssl_key`, `ssl-key`) | — | Путь к приватному ключу клиента; требует `sslcert`. |
| `options['sslpassword']` (алиас `ssl_passphrase`) | — | Пароль к приватному ключу клиента. |
| `options['ssl_peer_name']` | хост (или `localhost` для Unix-сокета) | Ожидаемое имя сервера для `verify-full` и SNI. |
| `options['connect_timeout']` | `5.0` | Таймаут подключения и handshake, сек.; должно быть конечным положительным числом, иначе `ConnectionException`. |
| `options['request_timeout']` | `30.0` | Таймаут запроса, сек.; должно быть конечным положительным числом, иначе `ConnectionException`. При таймауте соединение закрывается. |
| `options['statement_cache_size']` | `128` | Размер LRU-кеша prepared statements; `0` отключает кеш (prepare/execute/close на каждый вызов). Отрицательное или нецелое значение — `ConnectionException`. |

## Поведение протокола

- `query()` и `execute()` эквивалентны. Без параметров выполняется `COM_QUERY`; с параметрами — `COM_STMT_PREPARE` + `COM_STMT_EXECUTE`. Подготовленные выражения кэшируются по тексту SQL в LRU-кеше ограниченного размера; при вытеснении отправляется `COM_STMT_CLOSE` (ответа сервер не присылает), при ошибке выполнения выражение удаляется из кеша и закрывается, при `close()` закрываются все оставшиеся выражения.
- TLS: при включённом `sslmode` после server handshake проверяется `CLIENT_SSL`; клиент отправляет 32-байтный SSLRequest с `CLIENT_SSL`, выполняет TLS 1.2+/1.3 handshake (`stream_socket_enable_crypto`) и затем отправляет HandshakeResponse41 с тем же набором capability flags.
- Поддерживаются параметры `int`, `float`, `string`, `bool`, `null`; неподдерживаемые типы (например, объекты) отклоняются `InvalidArgumentException`. Результаты декодируются в `int`/`string`/`float`/`null` (буферные колонки и JSON — строки; `DECIMAL` — строка).
- Аутентификация: `mysql_native_password`, `caching_sha2_password` (fast auth и full auth через RSA; для full auth нужно расширение `openssl`). Full auth по plaintext-соединению запрещён по умолчанию; безопасен через TLS или явный opt-in `options['allow_public_key_retrieval'] = true` (риск MITM).
- `affectedRows()` и `lastInsertId()` заполняются из OK-пакета; `lastInsertId()` доступен и на соединении. SELECT/`RETURNING`-подобные ответы отдают строки, `affectedRows = 0`.
- Транзакции: `beginTransaction()` при вложенности создаёт `SAVEPOINT sp_<depth>`; `commit()`/`rollBack()` соответствующим образом фиксируют/откатывают savepoint. `transaction($callback)` фиксирует при успехе и откатывает при исключении; в колбэк передаётся `$this`. `commit()`/`rollBack()` без активной транзакции — `QueryException`.
- Ошибки протокола превращаются в `QueryException` с текстом запроса (исходная `ProtocolException` — в `getPrevious()`), при этом соединение помечается закрытым (`markBroken()`), подготовленные выражения сбрасываются и сокет закрывается, поэтому `ConnectionPool` не вернёт рассинхронизированное соединение в пул. Коды СУБД маппятся: `1062` → `UniqueConstraintViolationException`, `1451`/`1452` → `ForeignKeyConstraintViolationException`, `1213`/`1205` → `DeadlockException`, остальные → `QueryException`. При превышении `request_timeout`, ошибке sequence-номеров или превышении лимита многопакетного ответа (64 МБ) соединение закрывается и бросается `ConnectionException`/`QueryException`.
- `close()` идемпотентен, отправляет `COM_STMT_CLOSE` для подготовленных выражений и `COM_QUIT`; после закрытия запросы дают `ConnectionException`.

## Интеграция

Реализует контракты [`renesans/database`](../database/README.md) и используется через `ConnectionPool`, ORM и миграции. Для подключения из синхронного кода можно использовать `MysqlDriver::connect()` или `Renesans\Database\CoroutineRunner::run()`.

## Тесты

```bash
make test ARGS="--testsuite=DatabaseMysql"
docker compose exec -T php ./vendor/bin/phpunit packages/database-mysql/tests
```

Интеграционные тесты подключаются к сервису `mysql` из `docker-compose.yml` (`MYSQL_HOST` по умолчанию `mysql`, база/пользователь/пароль `renesans`); при недоступности сервера они пропускаются. Протокольные тесты TLS и prepared statements (переиспользование, LRU-вытеснение, `COM_STMT_CLOSE`) работают без сервера на локальном fake MySQL-сервере.
