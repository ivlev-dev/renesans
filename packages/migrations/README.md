# renesans/migrations

> Пакет входит в монорепозиторий Renesans и не публикуется отдельно в Packagist: подключение — через path-репозиторий `packages/*` корневого `composer.json` (см. [README](../../README.md)) или git-тег монорепозитория `v0.1.0`.

Миграции базы данных для Renesans: журнал применённых миграций, блокировки, откат, dry-run, сброс/пересоздание схемы, генерация миграций по diff ORM-схемы, сидеры (`Seeder`) и консольные команды.

Пространство имён: `Renesans\Migrations`.

## Установка

Пакет не публикуется в Packagist: подключите его через path-репозиторий к клону монорепозитория (`/path/to/renesans` замените на фактический путь). Во внешнем проекте скопируйте блок `repositories` из корневого [`composer.json`](../../composer.json) (там полная карта `options.versions` для линии `0.1.0`) и замените `url` на `/path/to/renesans/packages/*`, либо настройте репозиторий и установите пакет командами:

```bash
composer config repositories.renesans '{"type":"path","url":"/path/to/renesans/packages/*","options":{"symlink":true,"versions":{"renesans/migrations":"0.1.0"}}}'
composer require renesans/migrations:^0.1.0
```

Для транзитивных `renesans/*` добавьте их версии (`0.1.0`) в `options.versions`. Внутри монорепозитория пакет уже подключён.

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
`migrate()`/`rollback()`/`fresh()` перечитывают pending-список уже под `MigrationLock` (перед каждой
миграцией проверяется `has($version)`), поэтому параллельные запуски не применяют миграцию дважды
даже на MySQL без транзакционного DDL; `fresh()` и `wipe()` также выполняются под блокировкой.

## Ключевые классы

- [`AbstractMigration`](src/AbstractMigration.php) — базовый класс: `upSql()`/`downSql()` возвращают списки SQL-строк, `getDescription()`, `up()`/`down()` выполняют их через переданное соединение. Пустые и нестроковые операторы отклоняются.
- [`MigrationInterface`](src/MigrationInterface.php) — `up(ConnectionInterface $connection)` / `down(ConnectionInterface $connection)` для произвольной логики.
- [`MigrationLoader`](src/MigrationLoader.php) — `load()` возвращает `array<string, MigrationInterface>` (версия => миграция). Принимает каталоги и файлы; проверяет существование путей, формат версии `[A-Za-z0-9][A-Za-z0-9_.-]*`, дубли версий и тип возвращаемого значения.
- [`MigrationRepository`](src/MigrationRepository.php) — журнал в таблице (по умолчанию `migrations`): `ensureTable()`, `exists()`, `getRan()`, `loggedVersions()`, `pending()`, `getLastBatch()`, `getNextBatch()`, `getByBatch()`, `log()`, `remove()`, `has()`. Колонки: `version`, `name`, `batch`, `applied_at`, `execution_ms`.
- [`Migrator`](src/Migrator.php):
  - `pending(): list<string>`;
  - `migrate(?int $limit = null, bool $dryRun = false)` — `limit = 0` означает все ожидающие, `null` — без ограничения; каждая миграция получает новую партию (batch);
  - `rollback(?int $steps = null, bool $dryRun = false)` — `null` откатывает последнюю партию, `0` возвращает `[]`, иначе — последние `$steps` миграций в обратном порядке;
  - `install()` — создаёт таблицу журнала миграций, если её нет;
  - `wipe(): list<string>` — удаляет все пользовательские таблицы/представления в текущей схеме (через [`SchemaWiper`](src/SchemaWiper.php));
  - `fresh(): array` — `wipe()` + `migrate()` (все миграции заново с batch 1);
  - `reset(): array` — откатывает все применённые миграции независимо от batch;
  - `refresh(): array` — `reset()` + `migrate()`; возвращает объединённый список записей со статусами `rolled-back`/`migrated`;
  - `status()` — статусы `pending`, `applied`, `missing`;
  - `getRepository()`, `getLoader()`.
- [`SchemaWiper`](src/SchemaWiper.php) — удаление всех таблиц и представлений: SQLite (`sqlite_master`, отключает/восстанавливает `foreign_keys`), PostgreSQL (`pg_views`/`pg_matviews`/`pg_tables` с `CASCADE`), MySQL (`information_schema.TABLES`, `SET FOREIGN_KEY_CHECKS = 0/1`); неподдерживаемый драйвер отклоняется `MigrationException`.
- [`SeederInterface`](src/Seeder/SeederInterface.php), [`Seeder`](src/Seeder/Seeder.php), [`DatabaseSeeder`](src/Seeder/DatabaseSeeder.php) — контракт сидера (`run(): void`) и базовый класс: `dependencies(): list<class-string<SeederInterface>>`, `call(string|array $seeders)`, `log(string $message)`.
- [`SeederRegistry`](src/Seeder/SeederRegistry.php) — реестр сидеров (`add(instance|class-string)`, `has()`, `all()`, `resolve()`), поддерживает резолвер (в провайдере — через DI-контейнер).
- [`SeederRunner`](src/Seeder/SeederRunner.php) — топологический запуск сидеров с учётом `dependencies()`, защитой от циклов, пропуском уже запущенных в этом запуске, логированием `Seeding: <class>` / `Seeded: <class>` и пользовательских `log()`; `run(?array $classes = null, ?callable $logger = null): list<class-string>`.
- [`OrmSchemaDiffer`](src/OrmSchemaDiffer.php) — `diff(bool $dropExtraColumns = false): array{up: list<string>, down: list<string>, warnings: list<string>}` сравнивает метаданные ORM с БД: создаёт отсутствующие таблицы/колонки, по флагу удаляет лишние колонки, отличия типов и nullability и лишние таблицы отдаёт предупреждениями (авто-ALTER типов не генерируется).
- [`MigrationLock`](src/MigrationLock.php) / [`MigrationLockInterface`](src/MigrationLockInterface.php) — блокировка миграций: `pg_advisory_lock` в PostgreSQL, `GET_LOCK`/`RELEASE_LOCK` в MySQL, файловая блокировка `flock` в остальных драйверах (каталог по умолчанию `sys_get_temp_dir()`). Для `ConnectionPool` сессионная блокировка удерживается на закреплённом через `pin()` соединении до `release()`, включая миграционные запросы, и освобождается при ошибке/исключении.

## Команды

Команды вынесены в [`renesans/application-bindings`](../application-bindings/README.md) (`Renesans\Bindings\Migrations\Command\*`), наследуют `Renesans\Console\AbstractCommand` и требуют сервис `Migrator` в контейнере (через `MigrationServiceProvider`):

| Команда | Опции | Назначение |
|---------|-------|------------|
| `migrate` | `--dry-run`, `--limit=N` | Применить ожидающие миграции |
| `migrate:rollback` | `--steps=N`, `--dry-run` | Откатить миграции |
| `migrate:status` | — | Показать статусы миграций |
| `migrate:install` | — | Создать таблицу журнала миграций |
| `migrate:fresh` | `--force` | Удалить все таблицы/схему и выполнить все миграции заново |
| `migrate:reset` | `--force` | Откатить все применённые миграции |
| `migrate:refresh` | `--force` | Откатить все миграции и выполнить их заново |
| `migrate:diff` | `--name=schema_diff`, `--dry-run`, `--drop-extra-columns` | Сгенерировать миграцию по diff ORM-схемы |
| `make:migration <name>` | `--path=DIR` | Создать пустой файл миграции `YmdHis_<snake_name>.php` |
| `make:seeder <Name>` | `--path=DIR`, `--force` | Создать класс сидера (`user_seeder` → `UserSeeder`, поддерживается `App\\...\\Name`) |
| `db:seed` | `--class=Class[,Class...]`, `--force` | Запустить сидеры из `seeders.classes` или указанные через `--class` |
| `migrate:seed` | `--class=...`, `--force` | Псевдоним `db:seed` |

`migrate:fresh`, `migrate:reset`, `migrate:refresh`, `db:seed` и `migrate:seed` — разрушительные: при `app.env=production` (или `APP_ENV=production`) без `--force` команда завершается ошибкой с кодом 1. Dry-run поддерживается только для миграций, наследующих `AbstractMigration` и для `migrate`/`migrate:rollback`/`migrate:diff`.

## Сидеры

```php
<?php

declare(strict_types=1);

use Renesans\Migrations\Seeder\Seeder;

final class UserSeeder extends Seeder
{
    public function run(): void
    {
        $this->log('Seeding admin user...');
        // например, через EntityManager из контейнера или фабрики renesans/testing
    }
}
```

Сидер может объявить зависимости и вызывать другие сидеры (повторный запуск в рамках одного
`run()` пропускается, циклы считаются ошибкой):

```php
final class DatabaseSeeder extends Seeder
{
    public function dependencies(): array
    {
        return [RoleSeeder::class];
    }

    public function run(): void
    {
        $this->call(UserSeeder::class);
    }
}
```

Регистрация через конфиг:

```php
'seeders' => [
    'classes' => [
        App\Database\Seeders\DatabaseSeeder::class,
        App\Database\Seeders\UserSeeder::class,
    ],
    'path' => __DIR__ . '/database/seeders',
],
```

`seeders.classes` — строка или список class-string (по умолчанию
`[Renesans\Migrations\Seeder\DatabaseSeeder::class]`); каждый класс должен реализовывать
`SeederInterface`, иначе провайдер бросит `MigrationException`. Сидеры создаются через
DI-контейнер (можно внедрять зависимости в конструктор). `seeders.path` используется
`make:seeder` (по умолчанию `<basePath>/database/seeders`). `SeederRegistry` и `SeederRunner`
регистрируются как singleton, а команды миграций и сидов добавляются провайдером в
`console.commands`.

Неподдерживаемый драйвер, пустой `--class`, отсутствующий класс/файл сидера, циклические
зависимости и отсутствие `SeederRunner` возвращают код 1 и сообщение в stderr.

## Конфигурация и интеграция

`MigrationServiceProvider` регистрирует `Migrator`, `MigrationLoader`, `MigrationRepository`, `MigrationLock`, `SeederRegistry`, `SeederRunner` и добавляет команды в `console.commands`; для него нужны `ConnectionInterface` (обычно предоставляется `OrmServiceProvider` или провайдером БД) и сервис `EntityManager` для `migrate:diff`.

Опции конфигурации (`config`):

- `migrations.paths` — строка или список каталогов/файлов; по умолчанию `basePath('migrations')`, если каталог существует;
- `migrations.table` — имя таблицы журнала (по умолчанию `migrations`);
- `migrations.lock_key` — ключ блокировки (по умолчанию `renesans_migrations`, `null` или пустая строка отключают блокировку);
- `seeders.classes` — строка или список классов сидеров; по умолчанию `[DatabaseSeeder::class]`;
- `seeders.path` — каталог для `make:seeder`; по умолчанию `basePath('database/seeders')`.

Пример:

```php
<?php

declare(strict_types=1);

use Renesans\Application\Application;
use Renesans\Config\Config;
use Renesans\Bindings\Migrations\MigrationServiceProvider;
use Renesans\Bindings\Orm\OrmServiceProvider;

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
