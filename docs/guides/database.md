# База данных, SQLite, миграции и ORM

Пакеты: [`renesans/database`](../../packages/database/README.md),
[`renesans/database-sqlite`](../../packages/database-sqlite/README.md),
[`renesans/database-postgres`](../../packages/database-postgres/README.md),
[`renesans/database-mysql`](../../packages/database-mysql/README.md),
[`renesans/migrations`](../../packages/migrations/README.md),
[`renesans/orm`](../../packages/orm/README.md).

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

`OrmServiceProvider` регистрирует пулы, `EntityManager`, `MetadataFactory`, `EventManager`, `SchemaTool`
по конфигурации `database.connections` и `orm.classes`. `MigrationServiceProvider` добавляет миграции.
Команды: `orm:schema:create`, `orm:schema:drop`, `make:entity`, `migrate*`, `make:migration`.

## Схемы очередей и auth-хранилищ

Помимо ORM-схемы, через миграции создаются SQL-таблицы очередей и auth-хранилищ:

- `renesans/queue`: `QueueSchema` создаёт `queue_jobs`/`queue_failed_jobs` (с опциональным
  префиксом) и умеет отдавать `statements()`/`toSql('sqlite'|'pgsql'|'mysql')` для миграции;
  `DatabaseQueueDriver` работает через `ConnectionInterface` (лучше через `ConnectionPool`).
- `renesans/auth-storage`: `AuthSchema::statements('sqlite'|'pgsql'|'mysql')` создаёт таблицы
  OAuth2/OIDC/WebAuthn/2FA/remember/API/password-reset/email-verification/rate-limit; в `skeleton`
  таблицы с префиксом `app_` создаются миграцией `20261216000100_create_auth_tables.php`.

```php
<?php

declare(strict_types=1);

use Renesans\Queue\QueueSchema;

$queueSchema = new QueueSchema('app_');
$sql = $queueSchema->toSql('sqlite');
```

См. [`packages/orm/README.md`](../../packages/orm/README.md),
[`packages/migrations/README.md`](../../packages/migrations/README.md),
[`packages/queue/README.md`](../../packages/queue/README.md) и
[`packages/auth-storage/README.md`](../../packages/auth-storage/README.md).
