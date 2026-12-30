# Database, ORM and migrations

Renesans uses its own coroutine-compatible database core (`renesans/database`) and drivers
(`database-sqlite`, `database-postgres`, `database-mysql`), migrations (`renesans/migrations`) and a
DataMapper ORM (`renesans/orm`). PDO is not used.

## Connection pool and queries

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
    $pool->execute(
        'CREATE TABLE IF NOT EXISTS users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)',
    );

    $insert = $pool->execute('INSERT INTO users (name) VALUES (:name)', ['name' => 'Alice']);
    echo $insert->lastInsertId() . "\n";

    $row = $pool->query('SELECT id, name FROM users WHERE name = ?', ['Alice'])->first();

    $pool->transaction(static function ($tx): void {
        $tx->execute('INSERT INTO users (name) VALUES (?)', ['Bob']);
    });
});

$pool->close();
```

- Parameters: positional `?` or named `:name`, never mixed; placeholders in strings/comments and
  `::text` casts are ignored.
- `Result`: `rows()`, `rowCount()`, `affectedRows()`, `lastInsertId()`, `first()`, `scalar()`,
  `column()`.
- `ConnectionPool` creates connections lazily up to `maxConnections`, reuses idle connections,
  closes by `idleTimeout`/`maxLifetime`, pins a connection to the coroutine during transactions, and
  supports nested savepoints.
- All pool/connection operations (except SQLite `connect()` and MySQL `connect()` wrapping) must run
  inside a coroutine; use `CoroutineRunner::run()` from synchronous code.
- Errors: `ConnectionException`, `QueryException` (`getSql()`), `UniqueConstraintViolationException`,
  `ForeignKeyConstraintViolationException`, `DeadlockException`, `PoolTimeoutException`,
  `CoroutineRequiredException`.

### Drivers

| Driver | Name | Connection | Notes |
|---|---|---|---|
| SQLite | `sqlite` | file path or `:memory:` | worker process via `ext-sqlite3`/`proc_open`; WAL by default for files; `busy_timeout`, `foreign_keys`, `synchronous` |
| PostgreSQL | `pgsql` | TCP or Unix socket | own wire protocol v3; Simple/Extended Query; LRU prepared statements cache (`statement_cache_size`); `sslmode` (`disable`/`allow`/`prefer`/`require`/`verify-ca`/`verify-full`; default `verify-full` for remote hosts and `disable` for loopback/Unix; explicit `disable`/`allowInsecure=true` dev opt-out), optional mTLS (`sslcert`/`sslkey`/`sslpassword`) |
| MySQL | `mysql` | TCP or Unix socket | handshake v10; `mysql_native_password` and `caching_sha2_password` (full auth needs OpenSSL); `charset`; prepared statements cache; same TLS defaults/modes as PostgreSQL |

Driver-specific options and limits are covered in the Russian guide
[Drivers: SQLite, PostgreSQL, MySQL](../guides/database-drivers.md). In short: no PDO, no COPY/MySQL
compression/LOAD DATA, one request per connection (serialized by mutex), `lastInsertId()` is
`null` on PostgreSQL (use `RETURNING`, note SQLite returns string), request timeout closes the
connection.

## Migrations

A migration is a PHP file returning a `MigrationInterface` instance, but `AbstractMigration` allows
returning SQL statements:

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

`Migrator` wraps execution in `CoroutineRunner::run()`, stores the journal in `migrations` (name
configurable via `migrations.table`), and uses `pg_advisory_lock`/`GET_LOCK`/`flock` for locking.
Console commands: `migrate`, `migrate:rollback`, `migrate:status`, `migrate:diff`, `make:migration`.

## ORM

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

    public function __construct(string $name = '')
    {
        $this->name = $name;
    }

    public function getId(): ?int { return $this->id; }
    public function getName(): string { return $this->name; }
    public function setName(string $name): void { $this->name = $name; }
}

$pool = new ConnectionPool(
    new SqliteDriver(),
    new ConnectionOptions(driver: 'sqlite', database: ':memory:'),
);
$em = new EntityManager($pool);

CoroutineRunner::run(static function () use ($em): void {
    (new SchemaTool($em, [User::class]))->createSchema();

    $user = new User('Alice');
    $em->persist($user);
    $em->flush();

    $loaded = $em->find(User::class, $user->getId());
    $loaded?->setName('Alicia');
    $em->flush();

    $users = (new QueryBuilder($em, User::class, 'e'))
        ->orderBy('e.name', 'DESC')
        ->setMaxResults(10)
        ->getResult();
});
```

Attributes: `#[Entity]`, `#[Column]`, relations `#[OneToOne]`, `#[ManyToOne]`, `#[OneToMany]`,
`#[ManyToMany]`, `#[Version]`, plus `EntityManager` (identity map, UnitOfWork, lazy proxies,
events), `QueryBuilder` and `SchemaTool`. `OrmServiceProvider` wires pools, `EntityManager`,
`MetadataFactory`, `EventManager`, `SchemaTool` from `database.connections` and `orm.classes`;
`Renesans\Bindings\Migrations\MigrationServiceProvider` (from `renesans/application-bindings`)
adds migration commands. All providers/commands live in `Renesans\Bindings\<Domain>`; domain
packages contain classes only. Queue/auth SQL schemas: `QueueSchema` and `AuthSchema`
(SQLite/PostgreSQL/MySQL DDL). `AuthSchema` core lives in `renesans/auth-storage`; SQL stores are
split into `renesans/auth-storage-auth`, `-oauth2-server`, `-oauth2-client`, `-oidc`, `-webauthn`,
`-two-factor`, `-rate-limit` with BC aliases for old `Renesans\AuthStorage\Database*` names.
For existing databases run the idempotent `AuthSchema::upgrade($connection)` (creates the missing
`auth_remember_token_consumed`, adds `dpop_jkt`/`jwks`/`require_pushed_authorization_requests`/`email`/
`validator_hash` and unique indexes; duplicate `user_id` rows are preserved with a warning unless
`deduplicateUniqueIndexes: true` is passed explicitly) and `QueueSchema::upgrade($connection)` /
`create()` (adds the `metadata` column and unique/index DDL; duplicate `(queue, unique_id)` rows are
kept with a warning). Before migration affected OAuth2/email stores fail closed and database queue
`push()` fails on the legacy table. Remote MongoDB/Redis also default to verified TLS;
Qdrant/Manticore/S3 require HTTPS by default.

## Limitations

- Own wire protocols support core SQL/driver features only (no COPY, LISTEN/NOTIFY, MySQL
  compression/LOAD DATA, SQLite custom functions); advanced types are returned as strings.
- No transactions across multiple connections/rows in PHP memory beyond UnitOfWork flush; keep
  transaction scopes small and inside a coroutine.
- ORM is DataMapper (not Active Record); entities are plain classes and require metadata/attributes.
- SQLite `:memory:` is per connection in a pool; use a file database or `maxConnections: 1`.
- No automatic query retry; handle deadlocks/exceptions at application level.
- Migrations are PHP code — treat them as trusted; schema diff is a helper, review generated SQL.

See also: [Russian database guide](../guides/database.md),
[Database drivers](../guides/database-drivers.md), [API reference](../reference/api/index.md).
