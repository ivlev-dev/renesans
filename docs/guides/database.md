# База данных, SQLite, миграции и ORM

Пакеты: [`renesans/database`](https://github.com/ivlev-dev/renesans/blob/main/packages/database/README.md),
[`renesans/database-sqlite`](https://github.com/ivlev-dev/renesans/blob/main/packages/database-sqlite/README.md),
[`renesans/database-postgres`](https://github.com/ivlev-dev/renesans/blob/main/packages/database-postgres/README.md),
[`renesans/database-mysql`](https://github.com/ivlev-dev/renesans/blob/main/packages/database-mysql/README.md),
[`renesans/migrations`](https://github.com/ivlev-dev/renesans/blob/main/packages/migrations/README.md),
[`renesans/orm`](https://github.com/ivlev-dev/renesans/blob/main/packages/orm/README.md).

## Подключение и пул соединений

Операции с реальными драйверами выполняются внутри корутины. `CoroutineRunner::run()` помогает
вызвать такой код из синхронного скрипта.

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
    echo $insert->lastInsertId() . "\n";

    $row = $pool->query('SELECT id, name FROM users WHERE name = ?', ['Alice'])->first();

    $pool->transaction(static function ($tx): void {
        $tx->execute('INSERT INTO users (name) VALUES (?)', ['Bob']);
    });
});

$pool->close();
```

`ConnectionPool` лениво создаёт соединения до `maxConnections`, переиспользует idle-соединения,
поддерживает `acquireTimeout`, `idleTimeout`, `maxLifetime` и «закрепляет» соединение за корутиной
на время транзакции. Позиционные `?` и именованные `:name` параметры поддерживаются, но не смешиваются.
Исключения: `ConnectionException`, `QueryException`, `UniqueConstraintViolationException`,
`ForeignKeyConstraintViolationException`, `DeadlockException`, `PoolTimeoutException`,
`CoroutineRequiredException`.

Драйверы: `SqliteDriver` (worker-процесс на `ext-sqlite3`, без PDO), `PostgresDriver` (wire protocol v3,
SCRAM/MD5, extended query), `MysqlDriver` (handshake v10, caching_sha2, prepared statements).

## Миграции

Миграция — PHP-файл, возвращающий объект `MigrationInterface` или имя класса. `AbstractMigration`
позволяет вернуть списки SQL для `upSql()`/`downSql()`.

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
    new ConnectionOptions(driver: 'sqlite', database: __DIR__ . '/storage/database.sqlite'),
);

$migrator = new Migrator($connection, new MigrationLoader([__DIR__ . '/migrations']));

$pending = $migrator->pending();
$records = $migrator->migrate();
$status = $migrator->status();
$rolledBack = $migrator->rollback();
```

`Migrator` сам оборачивает работу в `CoroutineRunner::run()`. Журнал хранится в таблице `migrations`
(настраивается `migrations.table`), блокировки — `pg_advisory_lock` / `GET_LOCK` / `flock`.
`migrate()`/`rollback()`/`fresh()` перечитывают список pending-миграций уже под блокировкой (и
проверяют `has($version)` перед каждой), поэтому параллельные запуски не выполняют одну миграцию
дважды даже на MySQL без транзакционного DDL; `fresh()`/`wipe()` также выполняются под блокировкой.
Команды: `migrate`, `migrate:rollback`, `migrate:status`, `migrate:diff`, `make:migration`.

## ORM

DataMapper ORM: атрибуты `#[Entity]`, `#[Column]`, связи `#[OneToOne]`, `#[ManyToOne]`,
`#[OneToMany]`, `#[ManyToMany]`, `#[Version]`, `EntityManager`, `UnitOfWork`, идентити-мапа,
lazy-прокси, `QueryBuilder`, события и `SchemaTool`.

```php
<?php

declare(strict_types=1);

use Renesans\Database\ConnectionOptions;
use Renesans\Database\ConnectionPool;
use Renesans\Database\CoroutineRunner;
use Renesans\Database\Sqlite\SqliteDriver;
use Renesans\Orm\Attribute\Column;
use Renesans\Orm\Attribute\Entity;
use Renesans\Orm\EntityManager;
use Renesans\Orm\QueryBuilder;
use Renesans\Orm\SchemaTool;

#[Entity(table: 'users')]
final class User
{
    #[Column(type: 'int', primary: true, generated: true)]
    private ?int $id = null;

    #[Column(type: 'string', length: 100)]
    private string $name = '';

    #[Column(type: 'int')]
    private int $age = 0;

    public function __construct(string $name = '', int $age = 0)
    {
        $this->name = $name;
        $this->age = $age;
    }

    public function getId(): ?int { return $this->id; }
    public function getName(): string { return $this->name; }
    public function setName(string $name): void { $this->name = $name; }
    public function getAge(): int { return $this->age; }
}

$pool = new ConnectionPool(
    new SqliteDriver(),
    new ConnectionOptions(driver: 'sqlite', database: ':memory:'),
);
$em = new EntityManager($pool);

CoroutineRunner::run(static function () use ($em): void {
    (new SchemaTool($em, [User::class]))->createSchema();

    $user = new User('Alice', 30);
    $em->persist($user);
    $em->flush();

    $loaded = $em->find(User::class, $user->getId());
    $loaded?->setName('Alicia');
    $em->flush();

    $adults = (new QueryBuilder($em, User::class, 'e'))
        ->where('e.age >= ?', 18)
        ->orderBy('e.age', 'DESC')
        ->setMaxResults(10)
        ->getResult();
});
```

`Renesans\Bindings\Orm\OrmServiceProvider` и `Renesans\Bindings\Migrations\MigrationServiceProvider`
(пакет `renesans/application-bindings`) регистрируют пулы, `EntityManager`, `MetadataFactory`,
`EventManager`, `SchemaTool` по конфигурации `database.connections` и `orm.classes`, а также
добавляют миграции и команды `orm:schema:create`, `orm:schema:drop`, `make:entity`, `migrate*`,
`make:migration`. Доменные пакеты `orm`/`migrations` поставляют только классы/интерфейсы и
`Migrator`/`SchemaWiper` (без зависимости от `application`/`console`).

## Схемы очередей и auth-хранилищ

Помимо ORM-схемы, через миграции создаются SQL-таблицы очередей и auth-хранилищ:

- `renesans/queue`: `QueueSchema` создаёт `queue_jobs`/`queue_failed_jobs` (с опциональным
  префиксом) и умеет отдавать `statements()`/`toSql('sqlite'|'pgsql'|'mysql')` для миграции.
  Для существующей БД колонка `metadata` и уникальный индекс `(queue, unique_id)` добавляются
  идемпотентным `QueueSchema::upgrade($connection, $onWarning)` (его же вызывает `create()`):
  без этого `push()` на старой таблице падает SQL-ошибкой; при дублях `(queue, unique_id)`
  индекс не создаётся (данные сохраняются, предупреждение — в `$onWarning`/`error_log`).
  `DatabaseQueueDriver` работает через `ConnectionInterface` (лучше через `ConnectionPool`).
- `renesans/auth-storage`: ядро `AuthSchema` (`statements('sqlite'|'pgsql'|'mysql')`, `create()`,
  `upgrade()`, `drop()`) создаёт таблицы OAuth2/OIDC/WebAuthn/2FA/remember/API/password-reset/
  email-verification/rate-limit, включая `auth_remember_token_consumed` (tombstone reuse detection),
  колонки `dpop_jkt`, `require_pushed_authorization_requests`, `jwks`, `email`, `validator_hash` и
  уникальные индексы `user_id`. Для существующих БД обязательно выполните `AuthSchema::upgrade($connection)`:
  до миграции OAuth2-клиенты/токены/коды и email-токены читаются fail-closed, после — legacy-строки
  читаются с `null`/`false`/`[]`. Дубли `user_id` по умолчанию не удаляются: уникальный индекс не
  создаётся, предупреждение уходит в `onWarning`/`error_log`; явная очистка — только
  `upgrade($connection, deduplicateUniqueIndexes: true)` (оставляет самую позднюю строку по
  `expires_at DESC, created_at DESC` и сообщает число удалённых). SQL-классы хранилищ
  разнесены по пакетам `auth-storage-auth` (`DatabaseRememberTokenStore`, `DatabaseApiTokenStore`,
  `DatabasePasswordResetStore`, `DatabaseEmailVerificationStore`), `auth-storage-oauth2-server`,
  `auth-storage-oauth2-client`, `auth-storage-oidc`, `auth-storage-webauthn`,
  `auth-storage-two-factor`, `auth-storage-rate-limit` (namespace `Renesans\AuthStorage\<Domain>`,
  старые FQCN `Renesans\AuthStorage\Database*` — BC-алиасы при установленном адаптере). В `skeleton`
  таблицы с префиксом `app_` создаются миграцией `20261216000100_create_auth_tables.php`;
  для обновления существующей БД перезапустите миграцию/выполните `AuthSchema::upgrade()`.
- **TLS-дефолты драйверов:** PostgreSQL/MySQL автоматически включают `verify-full` для удалённых
  хостов и оставляют plaintext только для loopback/Unix-сокета; `sslmode=disable`/`allowInsecure=true`
  — явный dev opt-out. MongoDB/Redis включают TLS для удалённых хостов; `tls: false` — явный
  dev opt-out. Передавайте CA/клиентские сертификаты для приватных/self-signed CA.
- **Изоляция битых соединений:** ошибка протокола (в т.ч. `ProtocolException`/битый пакет MySQL,
  сбой worker SQLite) помечает соединение закрытым и удаляет его из пула, а `ConnectionPool::close()`
  закрывает и pinned-соединения открытых транзакций; `SqliteConnection` при ошибке протокола/
  несовпадении id/обрыве worker завершает процесс и очищает pipes (последующие операции —
  `ConnectionException`).

```php
<?php

declare(strict_types=1);

use Renesans\Queue\QueueSchema;

$queueSchema = new QueueSchema('app_');
$sql = $queueSchema->toSql('sqlite');
$queueSchema->upgrade($connection); // идемпотентно обновит существующие таблицы
```

См. [`packages/orm/README.md`](https://github.com/ivlev-dev/renesans/blob/main/packages/orm/README.md),
[`packages/migrations/README.md`](https://github.com/ivlev-dev/renesans/blob/main/packages/migrations/README.md),
[`packages/queue/README.md`](https://github.com/ivlev-dev/renesans/blob/main/packages/queue/README.md) и
[`packages/auth-storage/README.md`](https://github.com/ivlev-dev/renesans/blob/main/packages/auth-storage/README.md).

## Миграции fresh/reset/refresh, сиды и фабрики

- `Migrator`: `fresh()` (очистка схемы + все миграции заново), `reset()` (откат всех
  применённых миграций), `refresh()` (`reset` + `migrate`), `install()`, `wipe()`/`SchemaWiper`
  для SQLite/PostgreSQL/MySQL. Команды: `migrate:fresh`, `migrate:reset`, `migrate:refresh`,
  `migrate:install`; разрушительные операции в production требуют `--force`.
- **Сиды:** `SeederInterface`, базовый `Seeder` (`dependencies()`, `call()`, `log()`),
  `DatabaseSeeder`, `SeederRegistry`, `SeederRunner` (топологический порядок зависимостей,
  обнаружение циклов, логи `Seeding:`/`Seeded:`, повторный запуск пропускается). Команды:
  `db:seed [--class=...] [--force]`, `migrate:seed`, `make:seeder <Name> [--path=] [--force]`.
  Конфиг `seeders.classes`/`seeders.path` читает `Renesans\Bindings\Migrations\MigrationServiceProvider`.
- **Фабрики (`renesans/testing`):** `Factory<T>` — `make(array $attrs = [])`, `create()`,
  `count($n)`, `times($n)`, `state(array|callable)`, `sequence()`, `makeMany/createMany`;
  автозаполнение `#[Column]` по метаданным ORM (включая embedded и generated id), связи
  (объекты/фабрики/замыкания), `Fake` (seedable xorshift32: `int/float/bool/string/name/email/
  date/dateTime/uuid/word/sentence/text/randomElement/choice/pick`), `FactoryRegistry`.

```php
$user = UserFactory::new($em)->create(['email' => 'alice@example.com']);
$posts = PostFactory::new($em)->count(5)->state(['published' => true])->create();
```

## ORM: производительность и зрелость

- **N+1 устранён батч-загрузкой:** lazy `OneToMany`/`ManyToMany` догружаются одним
  `WHERE fk IN (...)` для всех уже гидратированных владельцев того же типа; lazy to-one прокси —
  одним `WHERE id IN (...)`; eager-коллекции, eager to-one (включая `final`-цели) и inverse
  `OneToOne` — на этапе батча гидрации (`findBy()` по N родителям делает константное число
  запросов).
- **Запись:** multi-row INSERT для сущностей с явными id, одинаковым набором колонок, без
  зависимостей внутри пачки и persist-слушателей; для generated id/связей — построчный путь с
  корректным `RETURNING`/`lastInsertId`. При ошибке `flush()` состояние UnitOfWork (снимки,
  identity map, новые сущности и отложенные изменения) откатывается, поэтому повторный `flush()`
  после устранения причины сбоя продолжает работу. `BackedEnum` сохраняется backing value без
  JSON-кавычек и читается обратно в enum. Выборка корневых сущностей с JOIN к to-many связи
  дедуплицирует строки (`SELECT DISTINCT alias.*` и дедупликация гидрации), а `count()`/`paginate()`
  считают уникальные корневые сущности.
- **`#[Embedded]`:** value-object поля разворачиваются в колонки с префиксом (`prefix`, включая
  вложенные embedded и `prefix: ''`), nullable embedded, DDL, гидрация, частичный UPDATE и
  criteria по dotted-путям (`['home.geo.lat' => ...]`). Ограничение: внутри embedded нельзя
  `primary/generated/Version`/связи; XML-embedded не поддерживается.
- **QueryBuilder:** `whereCriteria()`/`andWhereCriteria()`/`orWhereCriteria()` с операторами
  (`=`, `!=`, `>`, `>=`, `<`, `<=`, `IN`, `NOT IN`, `LIKE`, `IS NULL`, `BETWEEN`), `withDeleted()`/
  `onlyDeleted()`, `set()` + `update()`/`delete()` (DML; identity map не обновляется — вызывайте
  `EntityManager::clear()`/evict). Аргументы `update()`/`delete()` возвращают число затронутых строк.
- **Пагинация:** `Paginator` (`getItems()/items()`, `getTotal()`, `getPage()/getPerPage()/
  getLastPage()`, `getOffset()`, `hasNextPage()/hasPreviousPage()`, `getNextPage()/getPreviousPage()`,
  `isEmpty()`, URL-хелперы, `toArray()`, `JsonSerializable`, `IteratorAggregate`);
  `EntityManager::paginate($class, $criteria, $page, $perPage, $orderBy, $options)` и
  `EntityRepository::paginate(...)` (count + LIMIT/OFFSET, опции `withDeleted`/`onlyDeleted`/
  `maxPerPage`/`path`/`query`/`pageParameter`).
- **Репозитории:** `EntityRepositoryInterface`, `EntityRepository`, `ServiceEntityRepository`;
  `EntityManager::getRepository()` поддерживает кастомный класс через метаданные; методы
  `find`, `findAll`, `findBy`, `findOneBy`, `count`, `save`, `remove`, `paginate`, `getEntityManager`,
  `getClassName`, `getMetadata`.
- **Soft delete:** `SoftDeletableInterface` (`getDeletedAt/setDeletedAt/isDeleted`) +
  `SoftDeletableTrait`; `EntityManager::remove()` при реализации интерфейса обнуляет/ставит дату
  удаления, `restore()` восстанавливает; `Query`/`QueryBuilder` поддерживают `withDeleted()`/
  `onlyDeleted()`.
- **MongoDB-ODM:** criteria маппятся с имён свойств на поля; разрешены логические операторы
  `$and`/`$or`/`$nor` и явный allowlist condition-операторов (`$eq`, `$ne`, `$gt`, `$gte`, `$lt`,
  `$lte`, `$in`, `$nin`, `$exists`, `$size`, `$type`, `$regex`, ...), а `$`-операторы вне списка
  (`$where`, `$expr` и т.п.), неизвестные поля и вложенные `$`-ключи в значениях отклоняются
  `OdmException` (защита от operator injection); sort допускает только `$meta`. Подробнее —
  [`packages/mongodb-odm/README.md`](https://github.com/ivlev-dev/renesans/blob/main/packages/mongodb-odm/README.md).
- **Ограничения:** составные FK в связях, XML-embedded, second-level cache, потоковая
  гидратация отсутствуют; `#[Embedded]`-критерии по вложенным полям работают в `findBy`/`QueryBuilder`.
