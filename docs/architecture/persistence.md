# Персистентность и auth-хранилища

Пакеты: [`renesans/database`](https://github.com/ivlev-dev/renesans/blob/main/packages/database/README.md),
[`renesans/database-postgres`](https://github.com/ivlev-dev/renesans/blob/main/packages/database-postgres/README.md),
[`renesans/database-mysql`](https://github.com/ivlev-dev/renesans/blob/main/packages/database-mysql/README.md),
[`renesans/database-sqlite`](https://github.com/ivlev-dev/renesans/blob/main/packages/database-sqlite/README.md),
[`renesans/mongodb`](https://github.com/ivlev-dev/renesans/blob/main/packages/mongodb/README.md),
[`renesans/mongodb-odm`](https://github.com/ivlev-dev/renesans/blob/main/packages/mongodb-odm/README.md),
[`renesans/orm`](https://github.com/ivlev-dev/renesans/blob/main/packages/orm/README.md),
[`renesans/migrations`](https://github.com/ivlev-dev/renesans/blob/main/packages/migrations/README.md),
[`renesans/redis`](https://github.com/ivlev-dev/renesans/blob/main/packages/redis/README.md),
[`renesans/cache`](https://github.com/ivlev-dev/renesans/blob/main/packages/cache/README.md),
[`renesans/auth-storage`](https://github.com/ivlev-dev/renesans/blob/main/packages/auth-storage/README.md) (ядро) и адаптеры
[`auth-storage-auth`](https://github.com/ivlev-dev/renesans/blob/main/packages/auth-storage-auth/README.md),
[`auth-storage-oauth2-server`](https://github.com/ivlev-dev/renesans/blob/main/packages/auth-storage-oauth2-server/README.md),
[`auth-storage-oauth2-client`](https://github.com/ivlev-dev/renesans/blob/main/packages/auth-storage-oauth2-client/README.md),
[`auth-storage-oidc`](https://github.com/ivlev-dev/renesans/blob/main/packages/auth-storage-oidc/README.md),
[`auth-storage-webauthn`](https://github.com/ivlev-dev/renesans/blob/main/packages/auth-storage-webauthn/README.md),
[`auth-storage-two-factor`](https://github.com/ivlev-dev/renesans/blob/main/packages/auth-storage-two-factor/README.md),
[`auth-storage-rate-limit`](https://github.com/ivlev-dev/renesans/blob/main/packages/auth-storage-rate-limit/README.md).

## Слои доступа к данным

```mermaid
flowchart TD
    App["Application / HTTP handler"] --> ORM["EntityManager + UnitOfWork + QueryBuilder"]
    App --> RawSQL["ConnectionPool / ConnectionInterface"]
    App --> ODM["MongoDB ODM DocumentManager"]
    App --> Redis["RedisClient"]
    App --> Cache["CacheItemPool / SimpleCache"]
    ORM --> DB["Database Core + SqlParameterCompiler"]
    RawSQL --> DB
    Migrations["Migrator + SchemaTool"] --> DB
    AuthStorage["AuthSchema + Database*Store"] --> DB
    DB --> PG["PostgresDriver"]
    DB --> MySQL["MysqlDriver"]
    DB --> SQLite["SqliteDriver worker process"]
    ODM --> Mongo["MongoDb Driver OP_MSG"]
    Cache --> Stores["MemoryStore / FileStore / RedisStore"]
    Stores --> Redis
    PG --> Loop["EventLoop + Coroutines"]
    MySQL --> Loop
    SQLite --> Loop
    Mongo --> Loop
    Redis --> Loop
```

## Database Core и пул

- `ConnectionInterface`: `query()`, `execute()`, `transaction()`, `beginTransaction()`, `commit()`,
  `rollBack()`, `inTransaction()`, `lastInsertId()`, `isClosed()`, `close()`, `getDriverName()`.
- `ConnectionPool` реализует `ConnectionInterface`: ленивое создание до `maxConnections`, idle-пул,
  `idleTimeout`/`maxLifetime`, FIFO-ожидание при лимите с `acquireTimeout` (`PoolTimeoutException`).
- Транзакция закрепляет соединение за корутиной до `commit()`/`rollBack()`; вложенные
  `beginTransaction()` увеличивают глубину (драйверы используют savepoints).
- Все операции требуют корутину; `CoroutineRunner::run()` запускает её из синхронного кода.
- `SqlParameterCompiler` поддерживает `?` и `:name` (не смешивая), игнорирует плейсхолдеры в
  строках/комментариях/кастах `::text`, повторяет именованные параметры.
- Исключения: `ConnectionException`, `QueryException`, `UniqueConstraintViolationException`,
  `ForeignKeyConstraintViolationException`, `DeadlockException`, `PoolTimeoutException`.

## Драйверы

| Драйвер | Протокол/особенности |
|---------|----------------------|
| `PostgresDriver` | wire protocol v3, SCRAM/MD5, extended query, типы, транзакции/savepoints, пул; TLS `verify-full` по умолчанию для удалённых хостов, plaintext только loopback/`sslmode=disable`/`allowInsecure` |
| `MysqlDriver` | handshake v10, `caching_sha2_password`/`mysql_native_password`, `COM_QUERY` и prepared statements; те же TLS-дефолты |
| `SqliteDriver` | worker-процесс на `ext-sqlite3`, неблокирующие pipes, без PDO; WAL, `busy_timeout`, `foreign_keys`, `synchronous` |
| `MongoDb` | BSON-кодек, `OP_MSG`, SCRAM-SHA-256, CRUD/aggregate, курсоры; TLS включён для удалённых хостов; ODM с `Document`/`Id`/`Field`/`Reference`; criteria допускают только allowlist операторов (`$and`/`$or`/`$nor`, condition-операторы), `$where`/`$expr` и неизвестные `$`-ключи отклоняются |

SQLite worker обрабатывает один запрос за раз на соединение, но несколько соединений к одному файлу
работают параллельно в корутинах; event loop при этом не блокируется.

## ORM и миграции

```mermaid
sequenceDiagram
    participant Handler
    participant EM as EntityManager
    participant UoW as UnitOfWork
    participant Meta as MetadataFactory
    participant DB as ConnectionInterface

    Handler->>EM: persist(entity)
    EM->>UoW: track entity
    Handler->>EM: flush()
    EM->>UoW: compute changesets
    UoW->>Meta: column mapping for class
    Meta-->>UoW: table, columns, relations
    UoW->>DB: beginTransaction if needed
    UoW->>DB: INSERT/UPDATE/DELETE in dependency order
    DB-->>UoW: affected rows / ids
    UoW-->>EM: clear changesets / identity map updated
    Handler->>EM: find(User::class, id)
    EM->>UoW: check identity map
    alt entity cached
        UoW-->>EM: managed entity
    else not cached
        EM->>DB: SELECT by primary key
        DB-->>EM: row
    end
```

- Маппинг: атрибуты `#[Entity]`, `#[Column]`, `#[Embedded]`, `#[OneToOne]`, `#[ManyToOne]`,
  `#[OneToMany]`, `#[ManyToMany]`, `#[Version]` или XML-маппинг (`XmlMappingLoader`).
  `#[Embedded]` разворачивает value-object в колонки с префиксом (включая вложенные embedded,
  nullable, dotted-пути в критериях); XML-embedded не поддерживается.
- `flush()` оборачивает изменения в транзакцию, генерирует `UPDATE` только по изменённым колонкам,
  поддерживает оптимистическую блокировку (`OptimisticLockException`), батч-загрузку связей
  (устранение N+1) и multi-row INSERT для сущностей с явными идентификаторами/одинаковыми
  колонками без зависимостей и persist-слушателей.
- `getReference()` возвращает lazy-прокси; прокси/коллекции соседних сущностей догружаются
  батчами `WHERE ... IN (...)`. Для `final`-сущностей — eager-загрузка.
- `QueryBuilder`: SELECT + `whereCriteria` (операторы `= != > >= < <= IN NOT IN LIKE IS NULL
  BETWEEN`), `withDeleted`/`onlyDeleted`, `update()`/`delete()`; `Paginator`,
  `EntityRepository`/`ServiceEntityRepository` (кастомный `repositoryClass`), soft delete через
  `SoftDeletableInterface`/`SoftDeletableTrait` и `EntityManager::restore()`. Команды
  `migrate:fresh`/`reset`/`refresh`/`install` очищают/пересоздают схему (`SchemaWiper`);
  сиды `SeederInterface`/`SeederRunner` (`db:seed`/`migrate:seed`/`make:seeder`); фабрики в
  `renesans/testing` (`Factory<T>`/`Fake`).
- `SchemaTool` генерирует `CREATE TABLE IF NOT EXISTS` под PostgreSQL/MySQL/SQLite, включая
  join-таблицы ManyToMany и колонки embedded-полей.
- `Migrator`: журнал `migrations` (`version`, `name`, `batch`, `applied_at`, `execution_ms`),
  `migrate()`, `rollback()`, `status()`, `pending()`, dry-run для `AbstractMigration`, блокировки
  `pg_advisory_lock`/`GET_LOCK`/`flock`; список pending перечитывается под блокировкой, `fresh()`/`wipe()`
  также сериализуются блокировкой (без TOCTOU при параллельных запусках); `OrmSchemaDiffer` строит
  diff ORM-схемы и БД.
- `flush()` при ошибке откатывает состояние UnitOfWork (снимки/identity map/новые сущности),
  eager to-one и to-many JOIN дедуплицируются/загружаются батчами без N+1; `BackedEnum` хранится
  как backing value.

## AuthStorage: SQL-схема

Ядро `renesans/auth-storage` содержит только `AuthSchema`, `TableNames`, `Dialect` и
`AbstractDatabaseStore`; доменные адаптеры вынесены в отдельные пакеты `renesans/auth-storage-*`
с BC-алиасами старых FQCN `Renesans\AuthStorage\Database*`:

- `auth-storage-auth` (`Renesans\AuthStorage\Auth`): API-токены, remember-me (tombstones reuse
  detection), password reset, email verification;
- `auth-storage-oauth2-server` (`Renesans\AuthStorage\OAuth2\Server`): clients, codes,
  access/refresh;
- `auth-storage-oauth2-client` (`Renesans\AuthStorage\OAuth2\Client`): state, tokens
  (`DatabaseTokenStore` требует callbacks и шифрует JSON токенов AEAD v2, fail-closed без них;
  legacy v1 читает и перезаписывает в v2 при следующем `save()`);
- `auth-storage-oidc` (`Renesans\AuthStorage\Oidc`): state, discovery cache, JWKS cache;
- `auth-storage-webauthn` (`Renesans\AuthStorage\WebAuthn`): challenges, credentials;
- `auth-storage-two-factor` (`Renesans\AuthStorage\TwoFactor`): secrets (шифрование at rest
  callbacks/AAD, fail-closed), recovery codes, time steps;
- `auth-storage-rate-limit` (`Renesans\AuthStorage\RateLimit`): CAS-бакеты rate limit.

`AuthSchema` создаёт и удаляет таблицы идемпотентно для SQLite, PostgreSQL и MySQL, поддерживает
префикс таблиц (`[A-Za-z_][A-Za-z0-9_]*`, до 16 символов). Список таблиц:

| Группа | Таблицы |
|--------|---------|
| OAuth2 server | `oauth2_clients`, `oauth2_authorization_codes`, `oauth2_access_tokens`, `oauth2_refresh_tokens` |
| OAuth2 client / OIDC | `oauth2_client_states`, `oauth2_client_tokens`, `oidc_client_states`, `oidc_discovery_cache`, `oidc_jwks_cache` |
| OAuth2 device / PAR / DPoP replay | Redis/in-memory хранилища (`RedisDeviceCodeStore`, `RedisPushedAuthorizationRequestStore`, `RedisDpopReplayStore`), SQL-схемой не покрыты |
| WebAuthn | `webauthn_credentials`, `webauthn_challenges` |
| Two-factor | `two_factor_users`, `two_factor_recovery_codes`, `two_factor_time_steps`, `two_factor_time_step_state` |
| Auth | `auth_remember_tokens`, `auth_remember_token_consumed`, `auth_api_tokens`, `auth_password_reset_tokens`, `auth_email_verification_tokens` |
| Rate limit | `rate_limit_buckets` |

Атомарность в SQL достигается транзакциями и условными `UPDATE`/`DELETE`:

- `consume` кода/состояния/токена — условное удаление/пометка `used = 1` в транзакции с CAS;
  remember-me дополнительно пишет tombstone selector в `auth_remember_token_consumed` и при
  повторном предъявлении возвращает `reused($userId)` (требуется обновление схемы/повторный
  `AuthSchema` для существующих БД);
- `consumeByHash` refresh-токена и `revokeFamily` — атомарный расход и отзыв всех
  refresh/access-токенов семейства;
- `DatabaseRecoveryCodeStore::consume` — CAS по исходному JSON-списку хешей с повтором;
- `DatabaseTimeStepStore::reserve` — монотонная проверка шага и отсутствие активной резервации;
- `DatabaseRateLimitStore` — оптимистичная блокировка по `version` с повтором при конфликте, включая
  `UniqueConstraintViolationException`/SQLite `DeadlockException`.

TTL в SQL не удаляет записи автоматически: `find`/`consume`/`purge`/`gc`/`cleanup` удаляют истёкшие
и повреждённые записи, поэтому очистку стоит запускать периодически.

## Redis и кэш

```mermaid
flowchart LR
    Client["RedisClient"] --> Pool["RedisPool"]
    Pool --> Conn["RedisConnection RESP3"]
    Conn --> Server["Redis 8"]
    Session["RedisSessionStore"] --> Client
    Cache["RedisStore / RedisSessionStore / RateLimit / OAuth2 / WebAuthn / 2FA"] --> Client
    Cache -.->|Lua atomic scripts| Server
```

- `RedisClient` — пул соединений, pipeline, `MULTI/EXEC`, pub/sub, `EVAL`; handshake `AUTH`/`HELLO 3`
  с fallback на RESP2, `SELECT`, `CLIENT SETNAME`.
- `RedisStore` (PSR-6/16) хранит `serialize()` значения в изолированном namespace
  `prefix . 'store:' . substr(sha256(prefix), 0, 16) . ':' . sha256(key)` с TTL `PX`; пустой
  `prefix` запрещён, старые ключи формата `prefix . sha256(key)` не читаются и не удаляются
  `clear()` (нужен одноразовый `SCAN`+`DEL`). Дефолтный `cache.prefix` — `renesans:cache:`
  (ранее `renesans:`), поэтому старые файловые/Redis-кэши становятся промахами.
- `TagAwareCacheItemPool` сериализует тег-индексы через `LockingStoreInterface::withLock`
  (MemoryStore Mutex, FileStore `flock`, RedisStore распределённая блокировка `SET NX PX`).
- `MemoryStore`/`FileStore`/`RedisStore` взаимозаменяемы через `StoreInterface`;
  `Renesans\Bindings\Cache\CacheServiceProvider` собирает их по конфигурации `cache.*`.
  `FileStore`/`RedisStore` по умолчанию разрешают только скаляры/массивы (`allowedClasses = []`),
  каталоги `0700`, файлы `0600`; Redis-клиент/адаптеры подключены через `suggest` и опциональны.
- Для rate-limit/OAuth2/WebAuthn/2FA Redis-реализации используют Lua для атомарного `consume`,
  `consumeByHash`, `revokeFamily`, `reserve` шага и CAS recovery-кодов; ошибки оборачиваются в
  доменные исключения. `RedisPool` отслеживает владение соединениями, а `subscribe()` не
  завершается по `commandTimeout`.

## Файлы, очереди, планировщик и секреты

- [`renesans/filesystem`](https://github.com/ivlev-dev/renesans/blob/main/packages/filesystem/README.md) — `FilesystemInterface` с
  `LocalFilesystem` (атомарная запись, защита от выхода за root/symlink) и `S3Filesystem`
  (AWS SigV4, path-style MinIO, presigned URL, `ListObjectsV2`, `UploadManager`); локальные
  подписанные URL проверяются через `UrlSigner`; S3 endpoint HTTPS по умолчанию
  (`allowInsecureHttp: true` — только явный dev opt-in). Qdrant/Manticore-клиенты также требуют
  HTTPS по умолчанию.
- [`renesans/queue`](https://github.com/ivlev-dev/renesans/blob/main/packages/queue/README.md) — `InMemoryQueueDriver`, `RedisQueueDriver`
  (Lua-операции ready/delayed/reserved) и `DatabaseQueueDriver` (SQLite/PostgreSQL/MySQL, схема
  `QueueSchema` с таблицами `queue_jobs`/`queue_failed_jobs`); воркеры с visibility timeout,
  продлением lease долгих задач (`QueueLeaseRenewalInterface`), повторами, экспоненциальным backoff
  и dead-letter. Сериализация только JSON, без `unserialize`.
- [`renesans/scheduler`](https://github.com/ivlev-dev/renesans/blob/main/packages/scheduler/README.md) — `CronExpression` (5 полей, таймзоны
  и DST), `Scheduler` с `claimRun()` и `withoutOverlapping`-блокировками; `InMemorySchedulerStore`
  для тестов и `RedisSchedulerStore` (атомарный Lua-claim минуты и `SET NX EX`-блокировки) для
  нескольких процессов, режим `daemon()`/`runDue()`; выполнение задач ограничено
  `taskTimeoutSeconds=300` (зависшая задача не блокирует тики).
- [`renesans/encryption`](https://github.com/ivlev-dev/renesans/blob/main/packages/encryption/README.md) — XChaCha20-Poly1305 через
  ext-sodium, envelope `v1:<kid>:...`, `KeyRing` с ротацией и повторным шифрованием, секреты из
  окружения/JSON-файла/композиции провайдеров.

См. также [гайд по БД и ORM](../guides/database.md), [гайд по Redis и кэшу](../guides/redis-cache.md),
[Production deployment](../guides/production.md).
