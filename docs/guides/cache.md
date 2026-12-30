# Кэш PSR-6/PSR-16

Пакет: [`renesans/cache`](https://github.com/ivlev-dev/renesans/blob/main/packages/cache/README.md). Пространство имён `Renesans\Cache`.
Корутино-безопасные хранилища в памяти, на файлах и в Redis, а также сервис-провайдер для
`Application`. Обзор Redis-клиента — в [Redis](redis.md), краткий общий пример — в
[Redis и кэш](redis-cache.md).

## Быстрый старт

```php
<?php

declare(strict_types=1);

use Renesans\Cache\CacheItemPool;
use Renesans\Cache\SimpleCache;
use Renesans\Cache\Store\FileStore;
use Renesans\Cache\Store\MemoryStore;
use Renesans\Cache\Store\RedisStore;

$fileStore = new FileStore(__DIR__ . '/var/cache', 'app');

$simple = new SimpleCache($fileStore);
$simple->set('user.1', ['name' => 'Alice'], 60);
$value = $simple->get('user.1');
$simple->has('user.1');

$pool = new CacheItemPool(new MemoryStore());
$item = $pool->getItem('stats');
if (!$item->isHit()) {
    $item->set(['visits' => 10])->expiresAfter(300);
    $pool->save($item);
}

// композитный ключ/namespace на уровне хранилища
$scoped = new SimpleCache($fileStore, namespace: 'http');
```

`SimpleCache` реализует PSR-16 (`get`, `set`, `delete`, `clear`, `has`, `getMultiple`, `setMultiple`,
`deleteMultiple`). `$ttl` — `int` (секунды), `DateInterval` или `null`; нулевой/отрицательный TTL
удаляет ключ и возвращает `true`. Ключи PSR-16 непустые, без `{}()/\@:`; ключи PSR-6 — только
`A-Za-z0-9_.`. Нарушение — `InvalidArgumentException` (реализует PSR-исключения).

`CacheItemPool` реализует PSR-6 (`getItem`, `getItems`, `hasItem`, `clear`, `deleteItem`,
`deleteItems`, `save`, `saveDeferred`, `commit`). `CacheItem` даёт `getKey()`, `get()`, `isHit()`,
`set()`, `expiresAt()`, `expiresAfter()`, `getExpiresAt()`, `isExpired()`, статический `hit()`.
`save()` принимает только `CacheItem` этого пакета. `getOrSet(string $key, callable $factory,
int|DateInterval|null $ttl = null)` выполняет single-flight: параллельные корутины с одним ключом
ждут вычисление первой (рекурсивный вызов того же ключа из той же корутины — `LogicException`).
`TagAwareCacheItemPool` добавляет теги: `saveWithTags($item, ['users'])`, `invalidateTag()`,
`invalidateTags()`; операции с тег-индексами сериализуются через
`LockingCacheItemPoolInterface::withLock`/`LockingStoreInterface::withLock` (MemoryStore — Mutex,
FileStore — `flock`, RedisStore — распределённая блокировка `SET NX PX` с Lua-снятием; для
сторонних store — in-process Mutex), что исключает потерю связей при конкурентной записи и гонку
`invalidateTag` с сохранением.

## Хранилища

`StoreInterface`: `get(string $key): ?CacheEntry`, `set(string $key, mixed $value, ?float $expiresAt)`,
`delete()`, `clear()`, `has()`. `BatchStoreInterface` (опциональное расширение) добавляет
`getMany()`, `setMany()`, `deleteMany()`; сторонние store работают через последовательный fallback.
`LockingStoreInterface` (опциональное расширение) добавляет `withLock(string $key, callable
$callback): mixed`; реализовано в `MemoryStore`/`FileStore`/`RedisStore`.
`CacheEntry` — readonly `value` и `expiresAt`.

- `MemoryStore` — массив в памяти процесса, ленивое удаление просроченных записей.
- `FileStore(string $directory, string $namespace = 'renesans', string $extension = '.cache',
  array $allowedClasses = [])` — каталог создаётся автоматически (новые `0700`), файлы `0600`,
  имена — SHA-256 namespace + SHA-256 ключа, запись атомарная (temp + `rename`). `clear()` удаляет
  только файлы своего namespace. Повреждённые файлы удаляются и считаются промахом.
- `RedisStore(RedisClient $redis, string $prefix = 'renesans:cache:',
  array $allowedClasses = [])` — пустой `$prefix` запрещён (`RedisStoreException`); изолированный
  namespace ключа: `prefix . 'store:' . substr(sha256(prefix), 0, 16) . ':' . sha256(key)`, TTL через
  `SET ... PX` (минимум 1 мс), `clear()` через `SCAN MATCH` только по этому namespace + пакетный
  `DEL`. Требует корутину.
- **BC-предупреждение (кэш):** формат ключей `RedisStore` изменился (появился namespace
  `store:<hash(prefix)>:`), а дефолтный `cache.prefix` в `CacheServiceProvider` сменился с
  `'renesans:'` на `'renesans:cache:'`. Старые записи Redis и файловые кэши (`FileStore` использует
  namespace в имени файла) после обновления недоступны (cache miss) и **не удаляются** новым
  `clear()`; для Redis удалите сиротские ключи одноразовым `SCAN MATCH '<old-prefix>*'` + `DEL`
  (или задайте прежний `cache.prefix`/`prefix` явно), для `FileStore` — очистите прежний namespace
  файлов. Пустой/пробельный `prefix` теперь даёт исключение (`RedisStoreException`/`CacheException`).

**Безопасность сериализации:** значения сериализуются PHP `serialize()`, но при чтении
`unserialize()` получает только явный `allowedClasses` (по умолчанию `[]` — разрешены скаляры и
массивы). Объекты/enum требуют перечисления классов в `allowedClasses`; недопустимый объект при
записи отклоняется `CacheException`/`RedisStoreException`, при чтении повреждённый элемент
удаляется и возвращается промах.

## Сервис-провайдер

```php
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

Провайдер регистрирует `StoreInterface`, `CacheItemPoolInterface`, `CacheInterface`,
`CacheItemPool`, `SimpleCache` и `cache.store.<name>`. `cache.default` должен существовать в
`cache.stores`; `cache.prefix` — префикс по умолчанию (переопределяется `namespace` для file и
`prefix` для redis). Для `redis` можно указать `connection` (массив или имя из `redis.connections`/
секции `redis.*`), иначе используется зарегистрированный в контейнере `RedisClient` или секция
`redis`. Созданные провайдером Redis-клиенты закрываются при `Application::shutdown()`.
Некорректная конфигурация — `CacheException`.

## Когда что использовать

- `MemoryStore` — тесты, короткоживущие вычисления в одном процессе;
- `FileStore` — один узел/общая ФС, кэш между перезапусками; права и namespace изолируют приложения;
- `RedisStore` — несколько воркеров/инстансов, общий TTL-кэш; для ответов HTTP-сервера есть также
  `Renesans\Http\Cache\ResponseCacheMiddleware`/`RedisResponseCacheStore`.

## Ограничения

- Кэш не является очередью/блокировкой: single-flight действует только внутри процесса;
  для распределённой координации используйте Redis-локи/свой стор.
- `FileStore`/`RedisStore` не разрешают произвольные классы по умолчанию — перечисляйте
  `allowedClasses` явно и не кэшируйте непроверенные объекты.
- `RedisStore::clear()` не агрессивнее `SCAN` + `DEL`, зависит от размера namespace и может быть
  медленным на больших базах.
- `FileStore::clear()` удаляет только свой namespace; чужие файлы не трогает.
- Нет тегов в PSR-6-интерфейсе: теги доступны только через `TagAwareCacheItemPool`; его
  тег-индексы сериализуются `LockingStoreInterface::withLock` (для `RedisStore` — распределённая
  блокировка; для сторонних store без блокировки действует только in-process Mutex).
- TTL в `FileStore` проверяется при чтении; фоновой сборки мусора нет (выполняйте очистку
  каталога/периодический `clear()` по расписанию).
- `ExpiresAt`/`DateTimeInterface` поддерживаются, но точность TTL в Redis — миллисекунды, в
  файловом хранилище — секунды/микросекунды PHP.

## Тесты

```bash
docker compose exec -T php ./vendor/bin/phpunit --testsuite Cache
docker compose exec -T php ./vendor/bin/phpstan analyse --memory-limit=1G packages/cache
```

## Батчи, теги, single-flight и безопасность

- **Батчи:** `BatchStoreInterface extends StoreInterface` (`getMany`, `setMany`, `deleteMany`);
  `MemoryStore`, `FileStore`, `RedisStore` его реализуют (Redis — `MGET` чанками по 256, `MSET`
  без TTL, pipeline `SET ... PX` при смешанных TTL, `DEL` чанками). `CacheItemPool::getItems()/
  deleteItems()/commit()` и `SimpleCache::getMultiple/setMultiple/deleteMultiple` используют
  батчи; для legacy-сторов/`StoreInterface` работает последовательный fallback.
- **Безопасная сериализация:** `FileStore`/`RedisStore` по умолчанию принимают только скаляры и
  массивы (`allowedClasses = []`). Объекты/enum разрешаются только явным списком в конструкторе
  или ключом `allowed_classes` в `CacheServiceProvider`; недопустимые/повреждённые записи не
  инстанцируются и удаляются. Каталоги `FileStore` создаются `0700`, файлы `0600` (атомарная
  запись temp+rename).
- **Теги:** `TagAwareCacheItemPool` — PSR-6 декоратор: `saveWithTags($key, $value, $ttl, $tags)`,
  `invalidateTag()`, `invalidateTags()`; хранит обратный индекс и очищает связи при
  пересохранении/удалении. Обновление индексов сериализуется через
  `LockingCacheItemPoolInterface`/`LockingStoreInterface::withLock` (MemoryStore — Mutex, FileStore
  — `flock`, RedisStore — `SET NX PX` + Lua unlock; сторонние store — in-process Mutex), поэтому
  конкурентные сохранения и `invalidateTag` не теряют связи. `saveDeferred`/`commit` теги не переносят.
- **Single-flight:** `CacheItemPool::getOrSet($key, $factory, $ttl = null)` объединяет
  конкурентные вызовы одного ключа в процессе/воркере (ожидание через корутины), ошибка
  пробрасывается ожидающим, рекурсивный вызов — `LogicException`. Работает в пределах одного
  процесса, не межворкерно.
- **Смежные файловые кэши:** `ConfigCache` (`renesans/config`) пишет JSON-конверт (`format: 2`)
  атомарно с правами каталога `0700`/файла `0600`, никогда не подключает его через
  `include`/`require`, отклоняет symlink, чужих владельцев и доступ group/others, проверяет
  свежесть `config/*.php` **и** `.env`/`.env.local` (изменение окружения инвалидирует кэш),
  игнорирует старые PHP-кэши и запрещает объекты/замыкания/ресурсы, декодируя payload с
  `allowed_classes=false` без объектов; проверка владельца требует `ext-posix` — без него кэш
  fail-closed (явный небезопасный opt-in `allowInsecureMissingPosixFallback(true)` использует
  `getmyuid()`); `ReflectionCache` (`renesans/reflection`) использует
  `unserialize(..., ['allowed_classes' => false])`, никогда не исполняет кэш как PHP, пишет
  `0700`/`0600` и проверяет владельца/права; `OpenApiRequestValidator` кэширует документ в
  JSON-файл (`openapi-<sha1>.json`, `0700`/`0600`) без исполнения PHP-кода.
- **HTTP response cache:** `ResponseCacheMiddleware` принимает `ResponseCacheStoreInterface`.
  `MemoryResponseCacheStore` — O(1) LRU (двусвязный список + map, `Vary`-бакеты, TTL,
  `expiredCount`/`evictionCount`), `RedisResponseCacheStore` — общий кеш для нескольких воркеров
  (`SCAN`, zset-LRU, лимит записей). `packages/http-core/composer.json` объявляет
  `renesans/redis` в `suggest` (Redis-адаптер опционален; адаптер находится в `http-core`).
