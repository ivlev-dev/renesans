# renesans/migrations

Миграции базы данных для Renesans: журнал применённых миграций, блокировки, откат, dry-run, генерация миграций по diff ORM-схемы и консольные команды.

Пространство имён: `Renesans\Migrations`.

## Установка

```bash
composer require renesans/migrations
```

Пакет работает поверх `renesans/database` и `renesans/orm` (для `migrate:diff`) и поддерживает драйверы `sqlite`, `pgsql`, `mysql`.

## Быстрый старт

Миграция — PHP-файл в каталоге миграций. Имя файла (без `.php`) становится версией; файлы и версии сортируются лексикографически. Файл должен вернуть объект `MigrationInterface` или имя класса, реализующего интерфейс.

`migrations/001_create_items.php`:

```php
<?php

declare(strict_types=1);

use Renesans\Migrations\AbstractMigration;

return new class extends AbstractMigration {
    public function getDescription(): string
    {
        return 'Create items';
    }

    public function upSql(): array
    {
        return ['CREATE TABLE items (id INTEGER PRIMARY KEY, name VARCHAR(100) NOT NULL)'];
    }

    public function downSql(): array
    {
        return ['DROP TABLE items'];
    }
};
```

Запуск миграций:

```php
<?php

declare(strict_types=1);

use Renesans\Database\ConnectionOptions;
use Renesans\Database\ConnectionPool;
use Renesans\Database\Sqlite\SqliteDriver;
use Renesans\Migrations\MigrationLoader;
use Renesans\Migrations\Migrator;

$connection = new ConnectionPool(
    new SqliteDriver(),
    new ConnectionOptions(driver: 'sqlite', database: __DIR__ . '/app.sqlite'),
);

$migrator = new Migrator($connection, new MigrationLoader([__DIR__ . '/migrations']));

$pending = $migrator->pending();
$records = $migrator->migrate();
$status = $migrator->status();
$rolledBack = $migrator->rollback();
```

`Migrator` сам оборачивает операции в `CoroutineRunner::run()`, поэтому вызывать его можно и вне корутины.

## Ключевые классы

- [`AbstractMigration`](src/AbstractMigration.php) — базовый класс: `upSql()`/`downSql()` возвращают списки SQL-строк, `getDescription()`, `up()`/`down()` выполняют их через переданное соединение. Пустые и нестроковые операторы отклоняются.
- [`MigrationInterface`](src/MigrationInterface.php) — `up(ConnectionInterface $connection)` / `down(ConnectionInterface $connection)` для произвольной логики.
- [`MigrationLoader`](src/MigrationLoader.php) — `load()` возвращает `array<string, MigrationInterface>` (версия => миграция). Принимает каталоги и файлы; проверяет существование путей, формат версии `[A-Za-z0-9][A-Za-z0-9_.-]*`, дубли версий и тип возвращаемого значения.
- [`MigrationRepository`](src/MigrationRepository.php) — журнал в таблице (по умолчанию `migrations`): `ensureTable()`, `exists()`, `getRan()`, `loggedVersions()`, `pending()`, `getLastBatch()`, `getNextBatch()`, `getByBatch()`, `log()`, `remove()`, `has()`. Колонки: `version`, `name`, `batch`, `applied_at`, `execution_ms`.
- [`Migrator`](src/Migrator.php):
  - `pending(): list<string>`;
  - `migrate(?int $limit = null, bool $dryRun = false)` — `limit = 0` означает все ожидающие, `null` — без ограничения; каждая миграция получает новую партию (batch);
  - `rollback(?int $steps = null, bool $dryRun = false)` — `null` откатывает последнюю партию, `0` возвращает `[]`, иначе — последние `$steps` миграций в обратном порядке;
  - `status()` — статусы `pending`, `applied`, `missing`;
  - `getRepository()`, `getLoader()`.
- [`OrmSchemaDiffer`](src/OrmSchemaDiffer.php) — `diff(bool $dropExtraColumns = false): array{up: list<string>, down: list<string>, warnings: list<string>}` сравнивает метаданные ORM с БД: создаёт отсутствующие таблицы/колонки, по флагу удаляет лишние колонки, отличия типов и nullability и лишние таблицы отдаёт предупреждениями (авто-ALTER типов не генерируется).
- [`MigrationLock`](src/MigrationLock.php) / [`MigrationLockInterface`](src/MigrationLockInterface.php) — блокировка миграций: `pg_advisory_lock` в PostgreSQL, `GET_LOCK`/`RELEASE_LOCK` в MySQL, файловая блокировка `flock` в остальных драйверах (каталог по умолчанию `sys_get_temp_dir()`).

## Команды

Команды наследуют `Renesans\Console\AbstractCommand` и требуют сервис `Migrator` в контейнере (через `MigrationServiceProvider`):

| Команда | Опции | Назначение |
|---------|-------|------------|
| `migrate` | `--dry-run`, `--limit=N` | Применить ожидающие миграции |
| `migrate:rollback` | `--steps=N`, `--dry-run` | Откатить миграции |
| `migrate:status` | — | Показать статусы миграций |
| `migrate:diff` | `--name=schema_diff`, `--dry-run`, `--drop-extra-columns` | Сгенерировать миграцию по diff ORM-схемы |
| `make:migration <name>` | `--path=DIR` | Создать пустой файл миграции `YmdHis_<snake_name>.php` |

Dry-run поддерживается только для миграций, наследующих `AbstractMigration`.

## Конфигурация и интеграция

`MigrationServiceProvider` регистрирует `Migrator`, `MigrationLoader`, `MigrationRepository`, `MigrationLock`; для него нужны `ConnectionInterface` (обычно предоставляется `OrmServiceProvider` или провайдером БД) и сервис `EntityManager` для `migrate:diff`.

Опции конфигурации (`config`):

- `migrations.paths` — строка или список каталогов/файлов; по умолчанию `basePath('migrations')`, если каталог существует;
- `migrations.table` — имя таблицы журнала (по умолчанию `migrations`);
- `migrations.lock_key` — ключ блокировки (по умолчанию `renesans_migrations`, `null` или пустая строка отключают блокировку).

Пример:

```php
<?php

declare(strict_types=1);

use Renesans\Application\Application;
use Renesans\Config\Config;
use Renesans\Migrations\MigrationServiceProvider;
use Renesans\Orm\OrmServiceProvider;

$app = new Application(__DIR__, new Config([
    'database' => [
        'default' => 'sqlite',
        'connections' => [
            'sqlite' => ['driver' => 'sqlite', 'database' => __DIR__ . '/app.sqlite'],
        ],
    ],
    'orm' => ['classes' => []],
    'migrations' => [
        'paths' => __DIR__ . '/migrations',
        'table' => 'migrations',
    ],
]));

$app->register(new OrmServiceProvider());
$app->register(new MigrationServiceProvider())->boot();
```

## Особенности

- Для SQLite и PostgreSQL DDL миграции выполняются в транзакции (если соединение ещё не в транзакции), для MySQL — без неё; при ошибке запись в журнал не остаётся, а при DDL-транзакции изменения откатываются.
- Партия (batch) увеличивается при каждом вызове `migrate()`, включая случаи, когда миграции применяются по одной через `--limit`.
- `MigrationLoader` подключает файлы через `require`, поэтому каждый файл должен возвращать новый экземпляр миграции (обычно анонимный класс).

## Тесты

```bash
docker compose exec -T php ./vendor/bin/phpunit packages/migrations/tests
# или из корня
make test ARGS="--testsuite=Migrations"
```
