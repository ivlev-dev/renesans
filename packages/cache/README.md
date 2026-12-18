# renesans/cache

PSR-6 и PSR-16 кэш с хранилищами в памяти, на файлах и в Redis, а также сервис-провайдером для `Application`.

## Установка

```bash
composer require renesans/cache
```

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

- `get($key, $default = null)`, `set($key, $value, $ttl = null): bool`, `delete($key): bool`, `clear(): bool`, `has($key): bool`.
- `getMultiple(iterable $keys, $default = null): iterable`, `setMultiple(iterable $values, $ttl = null): bool`, `deleteMultiple(iterable $keys): bool`.
- `$ttl` — `int` (секунды), `DateInterval` или `null` (бессрочно). Нулевой/отрицательный TTL удаляет ключ и возвращает `true`.
- Ключ должен быть непустой строкой и не содержать зарезервированные символы `{}()/\@:` (пробелы и Unicode допустимы). Нарушение — `Renesans\Cache\Exception\InvalidArgumentException`.
- Пространство имён — префикс `namespace:` к ключу хранилища.

## PSR-6: CacheItemPool

[`CacheItemPool`](src/CacheItemPool.php) реализует `Psr\Cache\CacheItemPoolInterface`; конструктор `new CacheItemPool(StoreInterface $store, string $namespace = '')`.

- `getItem($key)`, `getItems(array $keys = [])` (ассоциативный массив по ключам), `hasItem($key)`, `clear()`, `deleteItem($key)`, `deleteItems(array $keys)`.
- `save($item)`: принимает только [`CacheItem`](src/CacheItem.php) (чужие реализации — `InvalidArgumentException`). Просроченный элемент удаляется и возвращает `true`.
- `saveDeferred($item)` и `commit()`: отложенные сохранения применяются в `commit()`; повторное отложенное сохранение того же ключа перезаписывает предыдущее; `clear()` очищает и очередь deferred.
- Ключи PSR-6 строже PSR-16: непустая строка только из `A-Za-z0-9_.`.

[`CacheItem`](src/CacheItem.php):

- `getKey()`, `get()` (при промахе — значение по умолчанию, обычно `null`), `isHit()`, `set($value)`, `expiresAt(DateTimeInterface|null)`, `expiresAfter(int|DateInterval|null)`, `getExpiresAt(): ?float` (unix timestamp), `getRawValue()`, `isExpired()`, статический `CacheItem::hit($key, $value, ?float $expiresAt = null)`.
- Неподдерживаемые значения `expiresAt()`/`expiresAfter()` — `InvalidArgumentException`.

## Хранилища

Все реализуют [`StoreInterface`](src/Store/StoreInterface.php): `get(string $key): ?CacheEntry`, `set(string $key, mixed $value, ?float $expiresAt)`, `delete(string $key): bool`, `clear(): bool`, `has(string $key): bool`. [`CacheEntry`](src/Store/CacheEntry.php) — `readonly`-объект с `mixed $value` и `?float $expiresAt`.

- [`MemoryStore`](src/Store/MemoryStore.php) — массив в памяти процесса; просроченные записи удаляются лениво при обращении. Принимает любые ключи на уровне store.
- [`FileStore`](src/Store/FileStore.php) — конструктор `new FileStore(string $directory, string $namespace = 'renesans', string $extension = '.cache')`. Каталог создаётся автоматически и проверяется на запись; файлы именуются хешами `sha256(namespace) + '_' + sha256(key) + extension`, поэтому ключи любой формы безопасны. Значения сериализуются PHP `serialize()` (включая объекты; `allowed_classes => true`), запись атомарная через временный файл + `rename()`. `clear()` удаляет только файлы своего namespace. Повреждённые файлы удаляются и считаются промахом; ошибки ввода-вывода/сериализации — `CacheException`.
- [`RedisStore`](src/Store/RedisStore.php) — конструктор `new RedisStore(RedisClient $redis, string $prefix = 'renesans:cache:')`. Ключ Redis — `prefix . sha256(key)`, значение — PHP `serialize()`; TTL задаётся через `SET ... PX` (миллисекунды, минимум 1), `clear()` использует `SCAN MATCH` по префиксу с пакетным `DEL` (лимит итераций 1 000 000). Ошибки Redis оборачиваются в `RedisStoreException`. Операции выполняются в корутине (как и команды `RedisClient`).

## Сервис-провайдер

[`CacheServiceProvider`](src/CacheServiceProvider.php) читает конфигурацию:

```php
<?php

declare(strict_types=1);

use Renesans\Application\Application;
use Renesans\Cache\CacheServiceProvider;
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
- `cache.prefix` — префикс (по умолчанию `renesans:`): для `file` становится namespace по умолчанию, для `redis` — префиксом ключей. Переопределяется полями `namespace` (file) / `prefix` (redis).
- `cache.stores.<name>` — `driver`: `memory`, `file` (`path` обязателен), `redis`.
- Redis-хранилище берёт `connection` (массив опций или имя соединения из `redis.connections.<name>` / `redis.<name>`), иначе зарегистрированный в контейнере `RedisClient`, иначе корневую секцию `redis`. Поддерживается `connection.pool` (`max_connections`, `min_connections`, `max_idle`, `idle_timeout`, `acquire_timeout`). Созданные провайдером клиенты закрываются при `Application::shutdown()`; переданный из контейнера клиент не закрывается.
- Провайдер регистрирует `StoreInterface::class` (хранилище по умолчанию), `CacheItemPoolInterface::class`, `CacheInterface::class`, `CacheItemPool::class`, `SimpleCache::class`, а также сервисы `cache.store.<name>`. Некорректная конфигурация — `CacheException`.

## Интеграция

Зависит от `renesans/application`, `renesans/config`, `renesans/di`, `renesans/redis`. Может использоваться и без `Application` с любым из хранилищ напрямую. Исключения: `CacheException` реализует PSR-6/PSR-16 `CacheException`, `InvalidArgumentException` — оба PSR-интерфейса `InvalidArgumentException`.

## Тесты

```bash
make test ARGS="--testsuite=Cache"
docker compose exec -T php ./vendor/bin/phpunit packages/cache/tests
```

Тесты `RedisStore`/`CacheServiceProvider` требуют сервис `redis` из `docker-compose.yml` (хост `redis`, порт 6379).
