# Renesans Features

> Пакет входит в монорепозиторий Renesans и не публикуется отдельно в Packagist: подключение — через path-репозиторий `packages/*` корневого `composer.json` (см. [README](../../README.md)) или git-тег монорепозитория `v0.1.0`.

Feature flags с подключаемыми хранилищами, контекстными allow/deny-списками, детерминированным процентным rollout и взвешенными вариантами.

## FeatureFlag

```php
use Renesans\Features\FeatureFlag;

$flag = new FeatureFlag(
    name: 'checkout-v2',
    enabled: true,
    description: 'Новый checkout',
    rolloutPercentage: 25,
    variants: ['control' => 50, 'new' => 50],
    allowList: ['alice@example.com'],
    denyList: ['bob@example.com'],
);
```

- `name` — непустая строка;
- `rolloutPercentage` — `0..100` (по умолчанию `100`);
- `variants` — `array<string, int>` (строгие типы: строковый ключ, целочисленный вес >= 0), сумма `100` (пустой массив = без вариантов);
- `allowList` / `denyList` — списки непустых строк (не-строки отклоняются `InvalidFeatureFlagException`);
- `toArray()` / `fromArray()` — сериализация для хранилищ.

## FeatureManager

```php
use Renesans\Features\FeatureFlag;
use Renesans\Features\FeatureManager;

$features = FeatureManager::inMemory([
    'checkout-v2' => new FeatureFlag('checkout-v2', true, null, 25),
], defaultEnabled: false);

$features->isEnabled('checkout-v2', ['id' => 'user-42']);
$features->variant('checkout-v2', ['id' => 'user-42'], 'control');
```

Методы:

- `isEnabled(string $name, array $context = []): bool`;
- `variant(string $name, array $context = [], string $default = 'default'): string`;
- `define(FeatureFlag $flag, ?string $actor = null)` / `set(FeatureFlag $flag, ?string $actor = null)`, `get()`, `has()`, `forget(string $name, ?string $actor = null)`, `all()`, `active()` (флаги с `enabled = true`), `store()`;
- `FeatureManager::inMemory(array $flags = [], bool $defaultEnabled = false, FeatureAuditLogInterface|callable|null $audit = null, ?Closure $clock = null)`;
- неизвестный флаг: `isEnabled()` возвращает `$defaultEnabled`, `variant()` — `$default`.

### Порядок вычисления `isEnabled`

1. Флаг отсутствует → `$defaultEnabled`.
2. `enabled = false` → `false`.
3. Любой идентификатор контекста в `denyList` → `false` (deny важнее allow).
4. Любой идентификатор в `allowList` → `true` (обход rollout).
5. `rolloutPercentage <= 0` → `false`; `>= 100` → `true`.
6. Для частичного rollout нужен `bucketKey`; без него — `false`.
7. Bucket: `hexdec(hash('crc32b', "$name:$bucketKey")) % 100 < rolloutPercentage`. Значение стабильно для пары флаг+пользователь.

### Контекст и `bucketKey`

`FeatureContext` извлекает `bucketKey` из ключей (в порядке приоритета): `bucketKey`, `id`, `user_id`, `userId`, `email`; поддерживаются как верхний уровень контекста, так и вложенный `user` (`['user' => ['id' => ...]]`). Значения: непустые `string`, `int`, `float`, `Stringable`.

Идентификаторы для allow/deny-списков: `bucketKey`, `id`, `user_id`, `userId`, `email`, `tenant`, `tenant_id`, `tenantId` (верхний уровень и `user`). Сравнение точное, строковое.

### Варианты

`variant()`:

1. Флаг отсутствует/выключен/не прошёл rollout → `$default`.
2. `variants` пуст → `$default`.
3. Без `bucketKey` возвращается единственный вариант, если он один, иначе `$default`.
4. Bucket: `hexdec(hash('crc32b', "$name:variant:$bucketKey")) % 100`; выбирается вариант, в чей накопленный вес попало значение (порядок ключей массива сохраняется). Стабильно для пары флаг+пользователь.

## Хранилища

`FeatureStoreInterface`: `get(string $name): ?FeatureFlag`, `all(): array<string, FeatureFlag>`, `set(FeatureFlag $flag): void`, `delete(string $name): void`. `FeatureManager` кеширует прочитанные флаги (включая отрицательные) ограниченно (до 512 записей) с TTL по умолчанию 1.0 сек (5-й аргумент конструктора `$storeCacheTtlSeconds`, `0`/`null` отключает), инвалидирует кеш на `define`/`set`/`forget` и имеет `clearCache()`; это убирает обращения к store на каждый `isEnabled()`/`variant()`.

- `InMemoryFeatureStore(array $flags = [])` — в памяти.
- `ArrayFeatureStore(array $definitions = [])` — из конфиг-массива: значения `FeatureFlag`, `bool` (enabled), `int` (rollout, enabled=true) или массив опций (`description`, `enabled`, `rolloutPercentage`, `variants`, `allowList`, `denyList`; имя берётся из ключа, если `name` не указан). Поддерживает `set()`/`delete()`.
- `JsonFileFeatureStore(string $path, ?LoggerInterface $logger = null)` — персистентный JSON-файл вида `{"flags": {"name": {...}}}`. Запись атомарная (temp-файл в той же директории + `rename`) под эксклюзивной блокировкой `<path>.lock`. Пустой/отсутствующий файл читается как пустой набор. Ошибки чтения/JSON/валидации/записи логируются (если передан логгер) и бросают `FeatureStoreException`. Каталог для записи должен существовать и быть доступен на запись. Кеш чтения инвалидируется по `inode+ctime+mtime+size+dev`, а `mutate()` всегда перечитывает файл под `flock` без кеша, что исключает stale-запись при атомарных заменах в одну секунду.
- `RedisFeatureStore` — хранение флагов в Redis (см. ниже); требует `renesans/redis`.
- `DatabaseFeatureStore` — хранение флагов в таблице SQLite/PostgreSQL/MySQL (см. ниже); требует `renesans/database`.

### RedisFeatureStore

```php
use Renesans\Features\Store\RedisFeatureStore;
use Renesans\Redis\RedisClient;
use Renesans\Redis\RedisOptions;

$redis = new RedisClient(new RedisOptions(host: 'redis', port: 6379, password: getenv('REDIS_PASSWORD') ?: null));

$store = new RedisFeatureStore(
    redis: $redis,
    prefix: 'renesans:features:',
    ttlSeconds: null, // опционально: положительный TTL записи флага в секундах
);
```

- Конструктор не подключается к Redis: соединение открывается лениво на первой операции внутри корутины (`RedisClient`/`RedisPool`).
- Ключ флага: `<prefix>flag:<sha256(name)>` — имя флага не попадает в ключ, поэтому спецсимволы/пробелы безопасны и не ломают `SCAN`.
- `set()` — один `SET key json [EX ttl]`; `delete()` — `DEL key`; `get()` — `GET` + JSON-декодирование; `all()` — `SCAN MATCH <prefix>flag:*` + `pipeline GET`, результат отсортирован по имени.
- Формат JSON — `FeatureFlag::toArray()` (`JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES`). Повреждённый JSON, невалидный флаг или несовпадение ключа/имени дают `FeatureStoreException`.
- Ошибки Redis (нет соединения, команда, ошибка в pipeline) оборачиваются в `FeatureStoreException`.
- `ttlSeconds` (положительный `int`) включает истечение записей; по умолчанию `null` — флаги сохраняются бессрочно.
- `prefix()` возвращает настроенный префикс.

### DatabaseFeatureStore

```php
use Renesans\Features\Store\DatabaseFeatureStore;

$store = new DatabaseFeatureStore(
    connection: $connection, // ConnectionInterface (в т.ч. ConnectionPool)
    table: 'features',       // валидный SQL-идентификатор
    cacheTtlSeconds: 5.0,    // 0.0 отключает кеш; TTL in-memory кеша чтения
    clock: null,             // опционально: Closure(): float для тестов
);

$store->ensureSchema(); // CREATE TABLE IF NOT EXISTS для драйвера connection
```

SQL (параметры передаются только через `?`, имя таблицы валидируется как идентификатор и экранируется по диалекту):

```sql
-- SQLite / PostgreSQL ("features"; для своего имени замените идентификатор)
CREATE TABLE IF NOT EXISTS "features" (
  "name" VARCHAR(255) NOT NULL,
  "enabled" SMALLINT NOT NULL,
  "config" TEXT NOT NULL,
  "updated_at" BIGINT NOT NULL,
  PRIMARY KEY ("name")
)

-- MySQL (`features`, плюс ENGINE=InnoDB DEFAULT CHARSET=utf8mb4)
CREATE TABLE IF NOT EXISTS `features` (
  `name` VARCHAR(255) NOT NULL,
  `enabled` SMALLINT NOT NULL,
  `config` TEXT NOT NULL,
  `updated_at` BIGINT NOT NULL,
  PRIMARY KEY (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
```

- `name` — PK; `enabled` — `0/1` (`SMALLINT`, чтение понимает `bool`, `0/1`, `t/f/true/false`); `config` — JSON без `name`/`enabled` (`description`, `rolloutPercentage`, `variants`, `allowList`, `denyList`); `updated_at` — unix-время (`int`, из `clock`).
- `set()` — атомарный upsert (`ON CONFLICT (name) DO UPDATE` для SQLite/PostgreSQL, `ON DUPLICATE KEY UPDATE` для MySQL); `delete()` — `DELETE WHERE name = ?`; `all()` — `SELECT ... ORDER BY name`.
- `schemaSql(?string $driver = null)` возвращает DDL для `sqlite`/`pgsql`/`mysql` (можно сгенерировать SQL для миграций без подключения); `ensureSchema()` выполняет DDL на переданном соединении.
- In-memory кеш чтения (по умолчанию `5.0` сек): `get()` кеширует отдельные значения (включая отрицательные), `all()` — полный снимок; мутации `set()`/`delete()` и `invalidateCache()` сбрасывают кеш. При `cacheTtlSeconds = 0.0` кеш отключён. Изменения из другого процесса/инстанса видны после истечения TTL или после `invalidateCache()`. Методы `tableName()`, `cacheEnabled()`, `connection()` доступны для диагностики/тестов.
- Ошибки драйвера (`DatabaseException` и др.), невалидные строки/JSON и неподдерживаемый драйвер дают `FeatureStoreException`; `InvalidArgumentException` не используется.

## Аудит мутаций

Лёгкий независимый от `renesans/auth` аудит: `FeatureManager` опционально вызывает sink после успешной мутации `define()`/`set()`/`forget()`.

- `Renesans\Features\Audit\FeatureAuditEvent` — `timestamp`, `action` (`feature.created`, `feature.updated`, `feature.deleted`), `flag`, `actor` (по умолчанию `system`, пробельный/null actor нормализуется в `system`), `details` (только безопасная сводка: `enabled`, `rolloutPercentage`, количество `variants`/`allowList`/`denyList` — без description и значений allow/deny-списков). `toArray()` — для записи в лог/БД.
- `Renesans\Features\Audit\FeatureAuditLogInterface` — `record(FeatureAuditEvent $event): void`.
- `CallableFeatureAuditLog` — адаптер для `callable(FeatureAuditEvent): void` (можно передать callable напрямую в `FeatureManager`).
- `InMemoryFeatureAuditLog` — простое хранилище событий для тестов (`events()`, `count()`, `clear()`).

```php
use Renesans\Features\Audit\FeatureAuditEvent;
use Renesans\Features\FeatureFlag;
use Renesans\Features\FeatureManager;

$features = new FeatureManager(
    $store,
    defaultEnabled: false,
    audit: static function (FeatureAuditEvent $event): void {
        $logger->info('feature.audit', $event->toArray());
    },
);

$features->define(new FeatureFlag('checkout-v2', true, null, 25), actor: 'admin-42');
// event: action=feature.created, flag=checkout-v2, actor=admin-42, details=[...]
$features->set(new FeatureFlag('checkout-v2', false), actor: 'admin-42');
// event: action=feature.updated
$features->forget('checkout-v2', actor: 'admin-42');
// event: action=feature.deleted (пишется, если флаг существовал; actor по умолчанию system)
```

`define()`/`set()` определяют `created`/`updated` по наличию флага перед записью. `forget()` пишет `deleted` только для существующего флага. Исключение из sink пробрасывается вызывающему (запись в store к этому моменту уже выполнена); для асинхронной доставки оборачивайте sink самостоятельно.

## Сервис-провайдер (Application)

[`FeaturesServiceProvider`](../application-bindings/src/Features/FeaturesServiceProvider.php) регистрирует `FeatureManager`,
`FeatureContext` и `FeatureStoreInterface` из секции `features`:

```php
<?php

declare(strict_types=1);

use Renesans\Application\Application;
use Renesans\Config\Config;
use Renesans\Config\Env;
use Renesans\Features\FeatureContext;
use Renesans\Features\FeatureManager;
use Renesans\Features\FeatureStoreInterface;
use Renesans\Bindings\Features\FeaturesServiceProvider;

$app = new Application(__DIR__, new Config([
    'features' => [
        'default_enabled' => false,
        'context' => ['id' => 'user-42', 'tenant' => 'acme'],
        'store' => 'array', // array | memory | json_file | redis | database/db | массив | FeatureStoreInterface | id сервиса
        'flags' => [
            'checkout-v2' => false,
            'new-search' => 25,
            'recommendations' => [
                'description' => 'Новые рекомендации',
                'enabled' => true,
                'rolloutPercentage' => 50,
                'variants' => ['control' => 50, 'new' => 50],
                'allowList' => ['alice@example.com'],
                'denyList' => ['bob@example.com'],
            ],
        ],
        // для json_file:
        // 'path' => 'storage/features.json', // относительный путь считается от basePath приложения
        // 'logger' => LoggerInterface instance or service id,
        // для аудита мутаций: 'audit' => FeatureAuditLogInterface | callable | id сервиса,
    ],
]), new Env());

$app->register(new FeaturesServiceProvider());
$app->boot();

$features = $app->get(FeatureManager::class);
$context = $app->get(FeatureContext::class);
$enabled = $features->isEnabled('new-search', $context->all());
```

- `store` по умолчанию `array`: `ArrayFeatureStore` с определениями из `flags`. Поддерживаются
  драйверы `array`/`config`, `memory`/`in_memory` (`InMemoryFeatureStore`), `json_file`/`json`/`file`
  (`JsonFileFeatureStore`), `redis` (`RedisFeatureStore`), `database`/`db` (`DatabaseFeatureStore`).
  Для `json_file` путь задаётся в `store.path` или `path`
  (относительный резолвится от `basePath`); логгер — `store.logger`/`logger`, иначе
  зарегистрированный `LoggerInterface`.

Пример конфигурации Redis:

```php
'features' => [
    'store' => [
        'driver' => 'redis',
        'prefix' => 'renesans:features:',
        'ttl' => null,      // опционально положительный int (секунды)
        // вариант 1: готовый клиент в контейнере (RedisClient::class) или явно:
        // 'client' => RedisClient instance | 'app.redis' (id сервиса),
        // вариант 2: подключение (массив RedisOptions + необязательный pool):
        'connection' => [
            'host' => 'redis',
            'port' => 6379,
            'password' => getenv('REDIS_PASSWORD') ?: null,
            'database' => 15,
            'connect_timeout' => 2.0,
            'command_timeout' => 5.0,
            'pool' => [
                'max_connections' => 10,
                'min_connections' => 0,
                'max_idle' => 10,
                'idle_timeout' => 60.0,
                'acquire_timeout' => 5.0,
            ],
        ],
        // или 'connection' => 'default' — имя из redis.connections.<name> / redis.<name>
    ],
],
```

Порядок выбора Redis-клиента: `store.client` (instance/service id) → зарегистрированный в контейнере `RedisClient::class` → `store.connection` (массив опций или имя соединения в `redis.connections.<name>` / `redis.<name>`) → корневой конфиг `redis` с `host/port/...`. Клиент, созданный провайдером из конфига, закрывается при `shutdown()` приложения; конструктор `RedisFeatureStore` соединение не открывает.

Пример конфигурации БД:

```php
'features' => [
    'store' => [
        'driver' => 'database', // или 'db'
        // instance ConnectionInterface/ConnectionPool, id сервиса (ConnectionInterface::class),
        // либо null — используется зарегистрированный в контейнере ConnectionInterface/ConnectionPool
        'connection' => 'app.feature_db',
        'table' => 'features',
        'cache_ttl' => 5.0,     // 0 отключает in-memory кеш
        'ensure_schema' => false, // true — выполнить CREATE TABLE IF NOT EXISTS при построении store
    ],
],
```

Аудит в провайдере:

```php
'features' => [
    'audit' => static function (\Renesans\Features\Audit\FeatureAuditEvent $event): void {
        // sink
    },
    // или FeatureAuditLogInterface instance, или id сервиса в контейнере
],
```

- `default_enabled` (camelCase `defaultEnabled`) — значение для неизвестных флагов, по умолчанию `false`.
- `context` — массив для `FeatureContext`-сервиса по умолчанию (на запрос удобнее создавать
  `new FeatureContext([...])` или переопределять сервис в контейнере).
- В `store` можно передать готовый `FeatureStoreInterface`, id зарегистрированного сервиса
  (строка) или кастомный драйвер через `['driver' => 'service', 'id' => 'app.feature_store']`.
- Предварительно зарегистрированные в контейнере `FeatureStoreInterface`, `FeatureManager` или
  `FeatureContext` не перезаписываются. Некорректная конфигурация даёт `FeatureException`; ошибки
  хранилищ (JSON/Redis/БД, включая невалидный конфиг конструктора) — `FeatureStoreException`
  (наследник `FeatureException`).

Для самостоятельного подключения пакету нужны `php ^8.6`, `psr/log`; для `FeaturesServiceProvider`
также `renesans/application`. `RedisFeatureStore` требует `renesans/redis`, `DatabaseFeatureStore` —
`renesans/database` (драйверы — на стороне приложения: `database-sqlite` / `database-postgres` /
`database-mysql`). Эти пакеты стоит указать в `suggest` (или `require`, если используются всегда).
Тесты пакета дополнительно используют `renesans/coroutine`, `renesans/event-loop`, `renesans/config`
и драйверы БД.

## Исключения

`FeatureException` (базовое), `InvalidFeatureFlagException`, `FeatureStoreException`.
