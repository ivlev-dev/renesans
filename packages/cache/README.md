# renesans/cache

> Пакет входит в монорепозиторий Renesans и не публикуется отдельно в Packagist: подключение — через path-репозиторий `packages/*` корневого `composer.json` (см. [README](../../README.md)) или git-тег монорепозитория `v0.1.0`.

PSR-6 и PSR-16 кэш с хранилищами в памяти, на файлах и в Redis, а также сервис-провайдером для `Application`.

## Установка

Пакет не публикуется в Packagist: подключите его через path-репозиторий к клону монорепозитория (`/path/to/renesans` замените на фактический путь). Во внешнем проекте скопируйте блок `repositories` из корневого [`composer.json`](../../composer.json) (там полная карта `options.versions` для линии `0.1.0`) и замените `url` на `/path/to/renesans/packages/*`, либо настройте репозиторий и установите пакет командами:

```bash
composer config repositories.renesans '{"type":"path","url":"/path/to/renesans/packages/*","options":{"symlink":true,"versions":{"renesans/cache":"0.1.0"}}}'
composer require renesans/cache:^0.1.0
```

Для транзитивных `renesans/*` добавьте их версии (`0.1.0`) в `options.versions`. Внутри монорепозитория пакет уже подключён.

## Быстрый старт

```php
<?php

declare(strict_types=1);

use Renesans\Cache\CacheItemPool;
use Renesans\Cache\SimpleCache;
use Renesans\Cache\Store\FileStore;

$store = new FileStore(__DIR__ . '/var/cache', 'app');

$cache = new SimpleCache($store);
$cache->set('user.1', ['name' => 'Alice'], 60);
var_dump($cache->get('user.1'), $cache->has('user.1'));

$pool = new CacheItemPool($store);
$item = $pool->getItem('stats');
var_dump($item->isHit());

$item->set(['visits' => 10])->expiresAfter(300);
$pool->save($item);
```

## PSR-16: SimpleCache

[`SimpleCache`](src/SimpleCache.php) реализует `Psr\SimpleCache\CacheInterface`; конструктор `new SimpleCache(StoreInterface $store, string $namespace = '')`.

- `get($key, $default = null)`, `set($key, $value, $ttl = null): bool`, `delete($key): bool`, `clear(): bool`, `has($key): bool`. Удаление отсутствующего ключа в PSR-16/PSR-6 обёртках считается успешным (`true`); `deleteMany`/store `deleteMany` дедуплицируют ключи и возвращают `true` при отсутствии ошибок хранилища.
- `getMultiple(iterable $keys, $default = null): iterable`, `setMultiple(iterable $values, $ttl = null): bool`, `deleteMultiple(iterable $keys): bool`. Для store, реализующих `BatchStoreInterface`, выполняются одним батч-вызовом (`getMany`/`setMany`/`deleteMany`), иначе используется последовательный fallback.
- `$ttl` — `int` (секунды), `DateInterval` или `null` (бессрочно). Нулевой/отрицательный TTL удаляет ключ и возвращает `true`.
- Ключ должен быть непустой строкой и не содержать зарезервированные символы `{}()/\@:` (пробелы и Unicode допустимы). Нарушение — `Renesans\Cache\Exception\InvalidArgumentException`.
- Пространство имён — префикс `namespace:` к ключу хранилища.

## PSR-6: CacheItemPool

[`CacheItemPool`](src/CacheItemPool.php) реализует `Psr\Cache\CacheItemPoolInterface`; конструктор `new CacheItemPool(StoreInterface $store, string $namespace = '')`.

- `getItem($key)`, `getItems(array $keys = [])` (ассоциативный массив по ключам), `hasItem($key)`, `clear()`, `deleteItem($key)`, `deleteItems(array $keys)`. `getItems`, `deleteItems` и `commit()` используют батч-операции store (`getMany`/`setMany`/`deleteMany`), включая удаление просроченных записей одним вызовом.
- `save($item)`: принимает только [`CacheItem`](src/CacheItem.php) (чужие реализации — `InvalidArgumentException`). Просроченный элемент удаляется и возвращает `true`.
- `saveDeferred($item)` и `commit()`: отложенные сохранения применяются в `commit()` одним батчем; повторное отложенное сохранение того же ключа перезаписывает предыдущее; `clear()` очищает и очередь deferred.
- `getOrSet(string $key, callable $factory, int|DateInterval|null $ttl = null)`: возвращает значение из кеша или вычисляет и сохраняет его. Опциональная in-process single-flight защита: конкурентные корутины с тем же ключом ждут результат первой фабрики (ошибка фабрики пробрасывается всем ожидающим и снимает блокировку; рекурсивный вызов того же ключа даёт `LogicException`). Защита действует в пределах одного процесса/воркера, не распределённая.
- Ключи PSR-6 строже PSR-16: непустая строка только из `A-Za-z0-9_.`.

[`TagAwareCacheItemPool`](src/TagAwareCacheItemPool.php) — PSR-6 декоратор с групповой инвалидацией: `saveWithTags(CacheItemInterface $item, array $tags): bool`, `invalidateTag(string $tag): bool`, `invalidateTags(array $tags): bool`. Индексы тегов и обратный индекс ключа хранятся в том же пуле под служебным префиксом (`renesans_tag_` по умолчанию, только `A-Za-z0-9_.`). Повторное сохранение/удаление ключа очищает старые связи, `invalidateTags` удаляет связанные ключи и индекс тега; обновления индексов выполняются батчами (`getItems`/`saveDeferred`/`commit`/`deleteItems`), а опциональный `$indexTtlSeconds` (4-й аргумент конструктора) ограничивает время жизни индексов (индекс также наследует TTL сохраняемого элемента). Операции с тег-индексами сериализуются через `LockingCacheItemPoolInterface::withLock`/`LockingStoreInterface::withLock`: для MemoryStore — корутиновый Mutex, для FileStore — `flock`, для RedisStore — распределённая блокировка `SET NX PX` с владельческим watchdog-продлением TTL в корутине и атомарным снятием через Lua (TTL настраивается 4-м аргументом конструктора `$lockTtlMs`, по умолчанию 30000); для сторонних хранилищ/пулов без блокировки используется in-process Mutex. Это исключает потерю связей при конкурентной записи и гонку `invalidateTag` с сохранением. Deferred-элементы тегов не несут.

[`CacheItem`](src/CacheItem.php):

- `getKey()`, `get()` (при промахе — значение по умолчанию, обычно `null`), `isHit()`, `set($value)`, `expiresAt(DateTimeInterface|null)`, `expiresAfter(int|DateInterval|null)`, `getExpiresAt(): ?float` (unix timestamp), `getRawValue()`, `isExpired()`, статический `CacheItem::hit($key, $value, ?float $expiresAt = null)`.
- Неподдерживаемые значения `expiresAt()`/`expiresAfter()` — `InvalidArgumentException`.

## Хранилища

Все реализуют [`StoreInterface`](src/Store/StoreInterface.php): `get(string $key): ?CacheEntry`, `set(string $key, mixed $value, ?float $expiresAt)`, `delete(string $key): bool`, `clear(): bool`, `has(string $key): bool`. [`CacheEntry`](src/Store/CacheEntry.php) — `readonly`-объект с `mixed $value` и `?float $expiresAt`.

Опциональное расширение [`BatchStoreInterface`](src/Store/BatchStoreInterface.php) (наследует `StoreInterface`) добавляет `getMany(list<string> $keys): array<string, CacheEntry>`, `setMany(array<string, CacheEntry> $entries): void`, `deleteMany(list<string> $keys): bool`. Интерфейс вынесен отдельно, чтобы не ломать сторонние реализации `StoreInterface`: `CacheItemPool`/`SimpleCache` используют батчи для реализаций `BatchStoreInterface`, а для остальных применяют адаптер [`StoreBatchOperations`](src/Internal/StoreBatchOperations.php) с последовательным fallback.

Опциональное расширение [`LockingStoreInterface`](src/Store/LockingStoreInterface.php) (наследует `StoreInterface`) добавляет `withLock(string $key, callable $callback): mixed`; реализовано в MemoryStore, FileStore и RedisStore и используется `CacheItemPool::withLock()` из `LockingCacheItemPoolInterface`. Сторонние реализации `StoreInterface` остаются совместимыми и получают in-process Mutex fallback.

- [`MemoryStore`](src/Store/MemoryStore.php) — массив в памяти процесса; просроченные записи удаляются лениво при обращении. Принимает любые ключи на уровне store. Реализует батч-операции напрямую.
- [`FileStore`](src/Store/FileStore.php) — конструктор `new FileStore(string $directory, string $namespace = 'renesans', string $extension = '.cache', array $allowedClasses = [])`. Каталог создаётся автоматически (новые каталоги — `0700`, существующие не переразмечаются) и проверяется на запись; файлы создаются с правами `0600`. Файлы именуются хешами `sha256(namespace) + '_' + sha256(key) + extension`, поэтому ключи любой формы безопасны. Значения сериализуются PHP `serialize()`, но при чтении `unserialize()` получает только явный `allowed_classes` (по умолчанию `[]`); поддерживаются скаляры и массивы, объекты/`enum` — только если их классы перечислены в `$allowedClasses`. Запись объекта не из списка отклоняется с `CacheException`; файл со значением недопустимого класса считается повреждённым, удаляется и возвращает промах без инстанцирования объекта. Запись атомарная через временный файл (с правами `0600`) + `rename()`. `extension` валидируется (`^\.[A-Za-z0-9_.-]+$`, без `..`); `clear()` удаляет только файлы своего namespace, а также stale `.tmp.*` и незанятые lock-файлы namespace. Повреждённые файлы удаляются и считаются промахом; ошибки ввода-вывода/сериализации — `CacheException`. Батч-методы выполняют файловые операции циклом по записям; `deleteMany` идемпотентен. Значения `unserialize()` с ошибкой/исключением разрешённого класса трактуются как повреждённые (промах).
- [`RedisStore`](src/Store/RedisStore.php) — конструктор `new RedisStore(RedisClient $redis, string $prefix = 'renesans:cache:', array $allowedClasses = [])`; пустой префикс запрещён (`RedisStoreException`). Ключ Redis — `prefix . 'store:' . substr(sha256(prefix), 0, 16) . ':' . sha256(key)`, значение — PHP `serialize()` с тем же правилом `allowed_classes`: по умолчанию только скаляры и массивы, объекты/`enum` — только из явного списка классов; недопустимое значение при записи даёт `RedisStoreException`, при чтении — считается повреждённым (ключ удаляется, возвращается промах). TTL задаётся через `SET ... PX` (миллисекунды, минимум 1), `clear()` использует `SCAN MATCH` только по собственному namespace хранилища с пакетным `DEL` (лимит итераций 1 000 000), не затрагивая чужие ключи под широким префиксом. Батчи: `getMany` — `MGET` чанками по 256, `setMany` без TTL — `MSET`, с TTL — `pipeline` из `SET ... PX`, `deleteMany` — `DEL` чанками; повреждённые значения в `MGET` удаляются одним `DEL`. Ошибки Redis оборачиваются в `RedisStoreException`. Операции выполняются в корутине (как и команды `RedisClient`). `withLock` продлевает TTL блокировки watchdog-корутиной, пока выполняется callback (в синхронном режиме без event loop продление недоступно).
  - **Breaking/миграция:** прежние ключи без namespace `store:<hash(prefix)>:` больше не читаются новым `RedisStore` и не удаляются его `clear()` (остаются сиротами в Redis). После обновления старые записи дадут cache miss; удалите их одноразовым `SCAN MATCH '<old-prefix>*'` + `DEL` или сохраните прежний `prefix`/`cache.prefix` до очистки.

## Сервис-провайдер

[`CacheServiceProvider`](../application-bindings/src/Cache/CacheServiceProvider.php) читает конфигурацию:

```php
<?php

declare(strict_types=1);

use Renesans\Application\Application;
use Renesans\Bindings\Cache\CacheServiceProvider;
use Renesans\Cache\SimpleCache;
use Renesans\Config\Config;
use Renesans\Config\Env;

$app = new Application(__DIR__, new Config([
    'cache' => [
        'default' => 'files',
        'prefix' => 'app:',
        'stores' => [
            'memory' => ['driver' => 'memory'],
            'files' => ['driver' => 'file', 'path' => __DIR__ . '/var/cache'],
            'redis' => [
                'driver' => 'redis',
                'connection' => ['host' => 'redis', 'port' => 6379, 'database' => 0],
            ],
        ],
    ],
]), new Env());

$app->register(new CacheServiceProvider());
$app->boot();

$cache = $app->get(SimpleCache::class);
$cache->set('key', 'value', 10);
```

- `cache.default` — имя хранилища по умолчанию (по умолчанию `default`); должно присутствовать в `cache.stores`.
- `cache.prefix` — непустой префикс (по умолчанию `renesans:cache:`, ранее `renesans:`): для `file` становится namespace по умолчанию, для `redis` — базой изолированного namespace ключей. Переопределяется непустыми полями `namespace` (file) / `prefix` (redis). Смена дефолта меняет namespace/ключи `FileStore`/`RedisStore`: старые записи становятся недоступны (cache miss) и не удаляются `clear()`; задайте прежний `cache.prefix: 'renesans:'` на время миграции либо очистите старые ключи/файлы. Пустой/пробельный `cache.prefix` — `CacheException`.
- `cache.stores.<name>` — `driver`: `memory`, `file` (`path` обязателен), `redis`. Для `file` и `redis` поддерживается `allowed_classes` — список классов, объекты которых разрешено сериализовать в это хранилище (по умолчанию `[]`, только скаляры и массивы).
- Redis-хранилище берёт `connection` (массив опций или имя соединения из `redis.connections.<name>` / `redis.<name>`), иначе явно зарегистрированный в контейнере `RedisClient` (`Container::isRegistered()`, а не автовайринг класса), иначе корневую секцию `redis`. Поддерживается `connection.pool` (`max_connections`, `min_connections`, `max_idle`, `idle_timeout`, `acquire_timeout`). Созданные провайдером клиенты закрываются при `Application::shutdown()`; переданный из контейнера клиент не закрывается.
- Провайдер регистрирует `StoreInterface::class` (хранилище по умолчанию), `CacheItemPoolInterface::class`, `CacheInterface::class`, `CacheItemPool::class`, `SimpleCache::class`, а также сервисы `cache.store.<name>`. Некорректная конфигурация — `CacheException`.

## Интеграция

Зависит от `renesans/config`, `renesans/di`, `renesans/coroutine`, `renesans/event-loop`. `renesans/redis` опционален (`suggest`) — нужен только для `RedisStore`, а `renesans/application-bindings` — для `CacheServiceProvider` (`Renesans\Bindings\Cache\CacheServiceProvider`). Может использоваться и без `Application` с любым из хранилищ напрямую. Исключения: `CacheException` реализует PSR-6/PSR-16 `CacheException`, `InvalidArgumentException` — оба PSR-интерфейса `InvalidArgumentException`.

## Тесты

```bash
make test ARGS="--testsuite=Cache"
docker compose exec -T php ./vendor/bin/phpunit packages/cache/tests
```

Тесты `RedisStore`/`CacheServiceProvider` требуют сервис `redis` из `docker-compose.yml` (хост `redis`, порт 6379).
