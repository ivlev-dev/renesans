# Feature flags

Пакет: [`renesans/features`](https://github.com/ivlev-dev/renesans/blob/main/packages/features/README.md). Пространство имён
`Renesans\Features`. Флаги с подключаемыми хранилищами, allow/deny-списками, детерминированным
процентным rollout и взвешенными вариантами.

## Быстрый старт

```php
<?php

declare(strict_types=1);

use Renesans\Features\FeatureFlag;
use Renesans\Features\FeatureManager;

$features = FeatureManager::inMemory([
    'checkout-v2' => new FeatureFlag(
        name: 'checkout-v2',
        enabled: true,
        description: 'Новый checkout',
        rolloutPercentage: 25,
        variants: ['control' => 50, 'new' => 50],
        allowList: ['alice@example.com'],
        denyList: ['bob@example.com'],
    ),
], defaultEnabled: false);

$enabled = $features->isEnabled('checkout-v2', ['id' => 'user-42']);
$variant = $features->variant('checkout-v2', ['id' => 'user-42'], 'control');
```

`FeatureFlag` валидирует: непустое `name`, `rolloutPercentage` `0..100`, неотрицательные веса
`variants` с суммой `100`, списки непустых строк `allowList`/`denyList`. `toArray()`/`fromArray()`
используются хранилищами.

## Порядок вычисления

`FeatureManager::isEnabled(string $name, array $context = []): bool`:

1. Флаг отсутствует → `$defaultEnabled` (второй аргумент конструктора/`inMemory`, по умолчанию
   `false`).
2. `enabled = false` → `false`.
3. Любой идентификатор контекста в `denyList` → `false` (deny важнее allow).
4. Любой идентификатор в `allowList` → `true` (обход rollout).
5. `rolloutPercentage <= 0` → `false`, `>= 100` → `true`.
6. Для частичного rollout нужен `bucketKey`; без него — `false`.
7. Bucket: `hexdec(hash('crc32b', "$name:$bucketKey")) % 100 < rolloutPercentage`.

`variant(string $name, array $context = [], string $default = 'default'): string`:

1. Флаг отсутствует/выключен/не прошёл rollout → `$default`.
2. `variants` пуст → `$default`.
3. Без `bucketKey` возвращается единственный вариант, если он один, иначе `$default`.
4. Bucket: `hexdec(hash('crc32b', "$name:variant:$bucketKey")) % 100`, выбор по накопленному весу
   в порядке ключей.

`FeatureContext` извлекает `bucketKey` из ключей `bucketKey`, `id`, `user_id`, `userId`, `email`
(верхний уровень или вложенный `user`). Идентификаторы для allow/deny: `bucketKey`, `id`,
`user_id`, `userId`, `email`, `tenant`, `tenant_id`, `tenantId` (верхний уровень и `user`).
Сравнение строковое, точное. Результат стабилен для пары флаг+пользователь.

## Хранилища

`FeatureStoreInterface`: `get(name): ?FeatureFlag`, `all(): array`, `set(FeatureFlag): void`,
`delete(name): void`.

- `InMemoryFeatureStore(array $flags = [])`.
- `ArrayFeatureStore(array $definitions = [])` — из конфиг-массива: `FeatureFlag`, `bool`
  (enabled), `int` (rollout, enabled=true) или массив опций (`description`, `enabled`,
  `rolloutPercentage`, `variants`, `allowList`, `denyList`; `name` берётся из ключа).
- `JsonFileFeatureStore(string $path, ?LoggerInterface $logger = null)` — JSON `{"flags": {...}}`,
  атомарная запись (temp-файл + `rename`) под блокировкой `<path>.lock`. Пустой/отсутствующий файл —
  пустой набор; ошибки чтения/JSON/валидации/записи → `FeatureStoreException` (логируются при
  переданном логгере). Каталог для записи должен существовать.

`FeatureManager` также: `define()`, `set()`, `get()`, `has()`, `forget()`, `all()`, `active()`
(включённые флаги), `store()`. `FeatureManager::inMemory(array $flags = [], bool $defaultEnabled = false)`.
Для БД/Redis реализуйте `FeatureStoreInterface` в приложении.

## Ограничения

- Нет встроенного UI/админки и хранилищ Redis/БД — только in-memory/массив/JSON-файл.
- `JsonFileFeatureStore` рассчитан на один узел с общей файловой системой; для нескольких
  экземпляров приложения нужен внешний store.
- Rollout/варианты детерминированы по `crc32b`, а не криптографически равномерны; не используйте
  их для security-решений.
- Allow/deny сравнивают идентификаторы строково и по фиксированному набору ключей контекста.
- Изменения флагов не рассылают уведомления подписчикам: читайте значение на каждый запрос/операцию.

## Тесты

```bash
docker compose exec -T php ./vendor/bin/phpunit packages/features/tests
docker compose exec -T php ./vendor/bin/phpstan analyse --memory-limit=1G packages/features
```

## Redis и БД-хранилища

- **`RedisFeatureStore`** (`Renesans\Features\Store`): `new RedisFeatureStore($redisClient,
  prefix: 'renesans:features:', ttlSeconds: null)`; ключ `<prefix>flag:<sha256(name)>`, `GET`/`SET [EX]`/
  `DEL`, `all()` через `SCAN MATCH` + pipeline, JSON-формат `FeatureFlag::toArray()`, повреждённые
  данные/ошибки Redis → `FeatureStoreException`. Соединение открывается лениво при первой операции.
- **`DatabaseFeatureStore`**: `new DatabaseFeatureStore($connection, table: 'features',
  cacheTtlSeconds: 5.0, clock: null)`; `ensureSchema()`/`schemaSql(?string $driver = null)` для
  SQLite/PostgreSQL/MySQL. Таблица: `name` PK, `enabled` (`SMALLINT`), `config` (JSON без
  `name`/`enabled`), `updated_at` (unix-время). Параметризованные запросы, диалектный upsert
  (`ON CONFLICT`/`ON DUPLICATE KEY UPDATE`), in-memory TTL-кеш чтения с инвалидацией при
  `set()`/`delete()`/`invalidateCache()` (`cacheTtlSeconds: 0.0` отключает кеш). Изменения из
  другого процесса видны по истечении TTL/после инвалидации.
- Ограничения: AI-подобных распределённых транзакций нет; MySQL-вариант upsert использует
  `VALUES(col)` (совместимо с MySQL 8.4, но deprecated в новых 8.0.20+); локальный кеш не
  инвалидируется кросс-воркерно автоматически.

## Аудит мутаций

- `FeatureAuditEvent` (`timestamp`, `action` = `feature.created/updated/deleted`, `flag`, `actor`
  по умолчанию `system`, безопасная сводка `details`), `FeatureAuditLogInterface`,
  `CallableFeatureAuditLog`, `InMemoryFeatureAuditLog`.
- `FeatureManager` принимает `audit` (интерфейс/callable); события пишутся после успешной
  мутации `define()`/`set()`/`forget()`, actor можно передать параметром.
- `Renesans\Bindings\Features\FeaturesServiceProvider` (из `renesans/application-bindings`):
  драйверы `array`/`memory`/`json_file`/`redis`/`database`/`db`, секция `features.audit`,
  `ensure_schema`, кеш/TTL и префиксы; готовый `FeatureStoreInterface` из DI имеет приоритет.

## Сервис-провайдер

`Renesans\Bindings\Features\FeaturesServiceProvider` лениво регистрирует `FeatureManager`,
`FeatureContext`, `FeatureStoreInterface` и драйверы из конфига `features`; созданные
Redis-клиенты закрываются на `shutdown()`. Полные ключи конфигурации и примеры — в
`packages/features/README.md` и `packages/application-bindings/README.md`.
