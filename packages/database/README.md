# renesans/database

> Пакет входит в монорепозиторий Renesans и не публикуется отдельно в Packagist: подключение — через path-репозиторий `packages/*` корневого `composer.json` (см. [README](../../README.md)) или git-тег монорепозитория `v0.1.0`.

Корутино-совместимое ядро работы с БД: интерфейсы соединения и драйвера, пул соединений, результат запроса, компилятор параметров и иерархия исключений. Конкретные драйверы поставляются отдельными пакетами.

## Установка

Пакет не публикуется в Packagist: подключите его через path-репозиторий к клону монорепозитория (`/path/to/renesans` замените на фактический путь). Во внешнем проекте скопируйте блок `repositories` из корневого [`composer.json`](../../composer.json) (там полная карта `options.versions` для линии `0.1.0`) и замените `url` на `/path/to/renesans/packages/*`, либо настройте репозиторий и установите пакет командами:

```bash
composer config repositories.renesans '{"type":"path","url":"/path/to/renesans/packages/*","options":{"symlink":true,"versions":{"renesans/database":"0.1.0","renesans/database-sqlite":"0.1.0"}}}'
composer require renesans/database:^0.1.0 renesans/database-sqlite:^0.1.0
```

Для транзитивных `renesans/*` добавьте их версии (`0.1.0`) в `options.versions`. Внутри монорепозитория пакет уже подключён.

## Быстрый старт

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
    new ConnectionOptions('sqlite', database: ':memory:'),
    new PoolOptions(maxConnections: 1),
);

CoroutineRunner::run(static function () use ($pool): void {
    $pool->execute('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT NOT NULL)');
    $pool->execute('INSERT INTO users (name) VALUES (?)', ['Alice']);

    $result = $pool->query('SELECT id, name FROM users WHERE name = :name', ['name' => 'Alice']);

    echo $result->scalar() . ' ' . ($result->first()['name'] ?? '') . "\n";
});

$pool->close();
```

Пример выше использует драйвер из `renesans/database-sqlite`; ядро само по себе драйверов не содержит. Для SQLite `:memory:` пул всегда ограничивает число физических соединений одним, чтобы все корутины видели одну и ту же базу.

## Интерфейсы и классы

- [`ConnectionInterface`](src/ConnectionInterface.php): `query(string $sql, array $params = []): Result`, `execute(string $sql, array $params = []): Result`, `transaction(callable $callback): mixed`, `beginTransaction()`, `commit()`, `rollBack()`, `inTransaction()`, `lastInsertId(): ?string`, `isClosed()`, `close()`, `getDriverName(): string`. В колбэк `transaction()` передаётся соединение (или пул).
- [`DriverInterface`](src/DriverInterface.php): `connect(ConnectionOptions $options, ?EventLoop $loop = null): ConnectionInterface`, `getName(): string`.
- [`ConnectionOptions`](src/ConnectionOptions.php): `driver`, `host` (`127.0.0.1`), `port` (`0` — порт драйвера по умолчанию), `database`, `username`, `password`, `options` (массив). `ConnectionOptions::fromArray(array $config)` понимает `user` как алиас `username` (при наличии `username` приоритет у него), числовой `port` приводит к `int`, а неизвестные ключи складывает в `options`. `getOption(string $key, mixed $default = null)`.
- [`PoolOptions`](src/PoolOptions.php): `maxConnections` (10, ≥ 1), `minConnections` (0), `maxIdle` (10, ≥ 0), `idleTimeout` (60.0 с), `maxLifetime` (0.0 — без ограничения), `acquireTimeout` (5.0 с). Таймауты — конечные неотрицательные числа.
- [`ConnectionPool`](src/ConnectionPool.php) реализует `ConnectionInterface`: конструктор `__construct(DriverInterface $driver, ConnectionOptions $options, ?PoolOptions $poolOptions = null, ?EventLoop $loop = null)`. Дополнительно `stats(): array{created: int, idle: int, active: int, waiting: int, closed: bool}`, `pin()`/`unpin()` — закрепляют одно соединение за корутиной до парного `unpin()` (рефкаунт, совместим с транзакциями). Закреплённое соединение не возвращается в пул и не закрывается до `unpin()`.
- [`Result`](src/Result.php): `__construct(array $rows = [], int $affectedRows = 0, ?string $lastInsertId = null)`, `rows(): list<array<string, mixed>>`, `rowCount()`, `affectedRows()`, `lastInsertId()`, `first(): ?array`, `scalar(): mixed` (первое значение первой строки), `column(int $index = 0): list<mixed>`.
- [`CoroutineRunner`](src/CoroutineRunner.php): `CoroutineRunner::run(callable $callback, ?EventLoop $loop = null): mixed` — внутри корутины просто вызывает `$callback`; вне корутины создаёт корутину и крутит цикл, пока она не завершится; если цикл уже запущен вне корутины — `LogicException`.

## Пул соединений

- Все операции (`query`, `execute`, `transaction`, `beginTransaction`, `commit`, `rollBack`) требуют выполнения внутри корутины; иначе `CoroutineRequiredException`.
- Соединения создаются лениво до `maxConnections`, переиспользуются из idle-списка, закрываются при истечении `idleTimeout`/`maxLifetime`, лишние сверх `maxIdle` вытесняются. Параметр `minConnections` валидируется, но пул не прогревает соединения заранее.
- При достижении лимита корутина ждёт освобождения соединения; по `acquireTimeout` бросается `PoolTimeoutException`. Ожидающие получают соединение в порядке FIFO.
- Транзакция «закрепляет» одно соединение за текущей корутиной до `commit()`/`rollBack()`. Вложенные `beginTransaction()` увеличивают глубину; `inTransaction()` проверяет наличие активной транзакции именно текущей корутины. Параллельные операции разных корутин получают разные соединения.
- При `ConnectionException` или закрытом соединении пул убирает его. `lastInsertId()` возвращает id последней операции текущей корутины и не смешивает значения между параллельными корутинами; внутри корутины без операций возвращается `null`. Вне корутины (обратная совместимость) возвращается id последнего соединения пула, на котором выполнялась операция. `getDriverName()` возвращает имя драйвера или `'pool'`, если оно пустое.
- `close()` закрывает idle- и pinned-соединения (включая открытые транзакции) и отклоняет ожидающих `ConnectionException`; повторный вызов безопасен. При `ConnectionException`/ошибке протокола соединение помечается закрытым и не возвращается в пул.

## Параметры SQL

Внутренний [`SqlParameterCompiler`](src/Internal/SqlParameterCompiler.php) поддерживает позиционные `?` и именованные `:name` параметры (не смешивая их), игнорирует плейсхолдеры в строках, комментариях, кавычках и приведениях `::text`, повторяющийся `:name` раскрывается в несколько позиций. Лишние/недостающие параметры и смешение стилей — `DatabaseException`. Драйверы используют его автоматически.

## Исключения

Все наследуют [`DatabaseException`](src/Exception/DatabaseException.php) (`RuntimeException`):

- `ConnectionException` — ошибка/закрытие соединения, таймаут запроса;
- `QueryException` — ошибка SQL, `getSql()` возвращает текст запроса;
- `UniqueConstraintViolationException`, `ForeignKeyConstraintViolationException`, `DeadlockException` — наследники `QueryException`, маппятся драйверами из кодов ошибок СУБД;
- `PoolTimeoutException` — не дождались свободного соединения;
- `CoroutineRequiredException` — операция вне корутины.

## Интеграция

Драйверы: [`renesans/database-postgres`](../database-postgres/README.md), [`renesans/database-mysql`](../database-mysql/README.md), [`renesans/database-sqlite`](../database-sqlite/README.md). На `ConnectionInterface`/`Result` опираются `renesans/orm` и `renesans/migrations`.

## Тесты

```bash
make test ARGS="--testsuite=Database"
docker compose exec -T php ./vendor/bin/phpunit packages/database/tests
```
