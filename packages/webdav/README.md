# renesans/webdav

> Пакет входит в монорепозиторий Renesans и не публикуется отдельно в Packagist: подключение — через path-репозиторий `packages/*` корневого `composer.json` (см. [README](../../README.md)) или git-тег монорепозитория `v0.1.0`.

WebDAV Class 2 сервер (RFC 4918) как PSR-15 `RequestHandlerInterface`. Пакет не работает с файлами сам: содержимое и структуру хранит ваш [`DavBackendInterface`](src/DavBackendInterface.php), dead properties — [`PropertyStoreInterface`](src/PropertyStoreInterface.php), блокировки — [`LockStoreInterface`](src/LockStoreInterface.php). По умолчанию для свойств и блокировок используются in-memory хранилища.

Пространство имён: `Renesans\WebDav`.

## Установка

Пакет не публикуется в Packagist: подключите его через path-репозиторий к клону монорепозитория (`/path/to/renesans` замените на фактический путь). Во внешнем проекте скопируйте блок `repositories` из корневого [`composer.json`](../../composer.json) (там полная карта `options.versions` для линии `0.1.0`) и замените `url` на `/path/to/renesans/packages/*`, либо настройте репозиторий и установите пакет командами:

```bash
composer config repositories.renesans '{"type":"path","url":"/path/to/renesans/packages/*","options":{"symlink":true,"versions":{"renesans/webdav":"0.1.0"}}}'
composer require renesans/webdav:^0.1.0
```

Для транзитивных `renesans/*` добавьте их версии (`0.1.0`) в `options.versions`. Внутри монорепозитория пакет уже подключён.

## Быстрый старт

```php
<?php

declare(strict_types=1);

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamInterface;
use Renesans\Http\Message\Stream;
use Renesans\Http\Router;
use Renesans\WebDav\DavBackendInterface;
use Renesans\WebDav\DavProperty;
use Renesans\WebDav\DavResource;
use Renesans\WebDav\DavServer;
use Renesans\WebDav\DavServerOptions;
use Renesans\WebDav\Exceptions\ConflictException;
use Renesans\WebDav\Exceptions\NotFoundException;
use Renesans\WebDav\InMemoryLockStore;
use Renesans\WebDav\InMemoryPropertyStore;
use Renesans\WebDav\PropertyStoreInterface;
use Renesans\WebDav\ResourceType;

final class MyStorage implements DavBackendInterface
{
    public function stat(string $path): ?DavResource
    {
        return null;
    }

    public function list(string $path): array
    {
        return [];
    }

    public function read(string $path): StreamInterface
    {
        throw new NotFoundException();
    }

    public function write(string $path, StreamInterface $content): void
    {
    }

    public function createCollection(string $path): void
    {
    }

    public function delete(string $path): void
    {
    }

    public function copy(string $source, string $destination, bool $deep = true): void
    {
    }

    public function move(string $source, string $destination): void
    {
    }
}

$server = new DavServer(
    new MyStorage(),
    new InMemoryPropertyStore(),
    new InMemoryLockStore(),
    new DavServerOptions(basePath: '/dav'),
);

$router = new Router();
$router->any('/dav', $server);
$router->any('/dav/{path:.*}', $server);
```

`DavServer` также можно повесить как middleware/обработчик напрямую: любой запрос, путь которого начинается с `basePath`, обслуживается WebDAV-методами.

## Публичный API бэкенда

[`DavBackendInterface`](src/DavBackendInterface.php) — единственный контракт для работы с файлами. Все пути нормализованные, абсолютные (`/`, `/docs/report.txt`), без `..` и trailing slash (кроме `/`). Потоки — PSR-7 `StreamInterface`.

| Метод | Назначение |
|-------|------------|
| `stat(string $path): ?DavResource` | Метаданные ресурса или `null`, если его нет. |
| `list(string $path): list<DavResource>` | Прямые дочерние элементы коллекции. |
| `read(string $path): StreamInterface` | Поток содержимого файла. |
| `write(string $path, StreamInterface $content): void` | Создать или заменить файл. |
| `createCollection(string $path): void` | Создать коллекцию; родитель уже существует. |
| `delete(string $path): void` | Удалить файл или коллекцию рекурсивно. |
| `copy(string $source, string $destination, bool $deep = true): void` | Скопировать файл/коллекцию; `$deep = false` — только сама коллекция без детей. |
| `move(string $source, string $destination): void` | Переместить файл/коллекцию (родитель назначения существует). |

[`AtomicDavBackendInterface`](src/AtomicDavBackendInterface.php) — опциональное расширение `DavBackendInterface` с методом `replace(string $source, string $destination): void`: атомарно заменить существующее назначение (файл или коллекцию) источником. При ошибке назначение остаётся прежним. Для файлового бэкенда используйте `rename()` в пределах одной ФС, а для случаев, где POSIX не умеет атомарно заменять непустую коллекцию, — внутренний fallback через временный backup с восстановлением при сбое.

В пакете есть готовый [`LocalDavBackend`](src/LocalDavBackend.php) поверх локальной директории (защита от symlink/path traversal, атомарная запись файлов и `replace()` через `rename`). Для S3/распределённых хранилищ реализуйте `AtomicDavBackendInterface` средствами бэкенда либо используйте fallback-транзакцию.

[`DavResource`](src/DavResource.php): `path`, `type` ([`ResourceType`](src/ResourceType.php) `File`/`Collection`), `contentLength`, `contentType`, `etag`, `lastModified` (`DateTimeImmutable`), `displayName`. ETag можно отдавать как с кавычками, так и без — сервер нормализует.

Ошибки бэкенда: бросайте наследников [`DavException`](src/DavException.php) — `NotFoundException` (404), `ConflictException` (409), `AccessDeniedException` (403), `PreconditionFailedException` (412), `UnsupportedMediaTypeException` (415), `MethodNotAllowedException` (405), `LockedException` (423), `InsufficientStorageException` (507), `BadRequestException` (400) или базовый `DavException` с нужным статусом. Прочие исключения превращаются в `500`.

Бэкенд можно выбирать на каждый запрос:

```php
$server = new DavServer(
    static fn (ServerRequestInterface $request): DavBackendInterface => $request->getAttribute('tenant')->storage,
);
```

## Dead properties

[`PropertyStoreInterface`](src/PropertyStoreInterface.php):

- `get(string $path): list<DavProperty>` — свойства ресурса;
- `set(string $path, array $properties): void` — заменить весь набор свойств ресурса;
- `remove(string $path): void` — удалить свойства ресурса.

[`DavProperty`](src/DavProperty.php) — `PropertyName $name` (`namespace`, `name`) и `xmlValue` (inner XML свойства). `DavProperty::text($namespace, $name, $text)` экранирует текстовое значение. Live-свойства (`resourcetype`, `getcontentlength`, `getcontenttype`, `getetag`, `getlastmodified`, `displayname`, `supportedlock`, `lockdiscovery`) вычисляются сервером; изменять свойства пространства имён `DAV:` через `PROPPATCH` нельзя (403).

## Блокировки

[`LockStoreInterface`](src/LockStoreInterface.php): `get(string $token): ?Lock`, `save(Lock $lock): void`, `delete(string $token): void`, `all(): list<Lock>`. [`Lock`](src/Lock.php) хранит токен `opaquelocktoken:...`, путь, область (`LockScope` exclusive/shared), глубину `0`/`-1` (infinity), owner XML, timeout и время истечения. [`LockManager`](src/LockManager.php) выполняет проверку конфликтов, установку, обновление, освобождение и очистку истёкших блокировок атомарно. Для истинной межузловой атомарности хранилище реализует [`AtomicLockStoreInterface`](src/AtomicLockStoreInterface.php): `transaction(callable $operation)` должен обеспечить взаимное исключение для всех узлов, разделяющих хранилище, на время read-modify-write операции. Вложенные вызовы `LockManager` не создают повторную транзакцию.

Готовые реализации и адаптеры:

- [`InMemoryLockStore`](src/InMemoryLockStore.php) — один процесс, транзакция без взаимного исключения (подходит для одиночного воркера).
- [`FileLockStore`](src/FileLockStore.php) — директория с lock-файлами (JSON, атомарная запись `temp + rename`, `flock` на `.transaction.lock`); координирует несколько процессов и хостов на общей ФС, где поддерживается `flock`.
- [`AtomicLockStoreAdapter`](src/AtomicLockStoreAdapter.php) — обёртка над любым legacy `LockStoreInterface` с внешним transaction runner (Redis, SQL, распределённый mutex), не добавляя обязательных зависимостей.

Пример распределённой координации через опциональный `renesans/redis` (`RedisClient` уже поддерживает `command()`):

```php
<?php

declare(strict_types=1);

use Renesans\Redis\RedisClient;
use Renesans\WebDav\AtomicLockStoreAdapter;

$redis = new RedisClient($redisOptions);
$adapter = new AtomicLockStoreAdapter(
    $legacyLockStore,
    static function (callable $operation) use ($redis): mixed {
        $key = 'webdav:locks:transaction';
        $owner = \bin2hex(\random_bytes(16));
        $deadline = \microtime(true) + 5.0;

        while ($redis->command('SET', $key, $owner, 'NX', 'PX', 10000) !== 'OK') {
            if (\microtime(true) >= $deadline) {
                throw new \RuntimeException('Unable to acquire lock store transaction');
            }

            \usleep(5000);
        }

        try {
            return $operation();
        } finally {
            $redis->command(
                'EVAL',
                'if redis.call("GET", KEYS[1]) == ARGV[1] then return redis.call("DEL", KEYS[1]) end return 0',
                1,
                $key,
                $owner,
            );
        }
    },
);
```

Для SQL-хранилища transaction runner должен открывать транзакцию/брать строковую или advisory-блокировку и коммитить/откатывать её вместе с `$operation()`. Проверка write-lock и операции изменения ресурса (`PUT`/`DELETE`/`MKCOL`/`COPY`/`MOVE`/`PROPPATCH`/`LOCK`/`UNLOCK`) сериализуются через тот же mutex `LockManager::exclusive()`. По умолчанию `Internal\FileMutex::default()` использует абсолютный cwd-независимый путь `<sys_get_temp_dir()>/renesans-webdav-locks-<uid>/default.lock`; при абсолютном `RENESANS_WEBDAV_LOCK_DIR` — `<dir>/renesans-webdav-locks/default.lock` (единый путь для воркеров/хостов на общей ФС); каталог создаётся `0700`, lock-файл `0600`, проверяются symlink/inode, есть coroutine-aware reentrancy. Путь можно явно задать через `new FileMutex($path)`, `new LockManager(..., mutex: $mutex)` или `new DavServer(..., mutex: $mutex)`. Без `AtomicLockStoreInterface` координация ограничена процессами на одном хосте (или хостами с общей ФС для `RENESANS_WEBDAV_LOCK_DIR`/same path); для нескольких хостов нужно shared-хранилище с `AtomicLockStoreInterface`. Предыдущие версии привязывали default-lock к `getcwd()` — при rolling deploy старые и новые воркеры могли использовать разные lock-файлы; обновите все воркеры/задайте общий `RENESANS_WEBDAV_LOCK_DIR`.

## Поддерживаемые методы

`OPTIONS`, `PROPFIND` (Depth `0`/`1`/`infinity`), `PROPPATCH`, `MKCOL`, `GET`/`HEAD` (ETag, Last-Modified, `If-None-Match`/`If-Modified-Since`), `PUT`, `DELETE`, `COPY`, `MOVE`, `LOCK`/`UNLOCK`.

`COPY`/`MOVE` выполняются через staging-транзакцию (`Internal\TransferTransaction`): копия сначала
пишется во временный путь рядом с назначением и проверяется. Если бэкенд реализует
`AtomicDavBackendInterface`, staging атомарно заменяет назначение через `replace()`; для `MOVE`
сначала делается копия существующего destination во временный backup, затем atomic `replace()`
staging → destination, и только после успешной замены удаляется исходник (при сбое удаления
исходник и destination восстанавливаются). Это исключает окно, в котором source уже удалён, а
destination ещё не заменён. Для бэкендов без интерфейса сохраняется fallback: перенос
существующего назначения в backup, затем перенос staging и откат/восстановление при ошибке.
Dead properties и блокировки destination очищаются после успешной замены, блокировки исходника
при `MOVE` переносятся/удаляются после успешного удаления исходника.

`LocalDavBackend`: ETag файла вычисляется из метаданных (`dev/ino/size/mtime/ctime`) без чтения
содержимого; запись потока идёт чанками в эксклюзивно созданный temp-файл с проверкой
symlink/containment, `DavServerOptions::$maxUploadBytes` (по умолчанию 64 MiB) и
`Content-Length`/`LimitedStream` дают `413 Payload Too Large`, `LocalDavBackend` принимает
необязательный `maxUploadBytes`. Служебные `.renesans-write-*`, `.renesans-replace-*`,
`.renesans-transfer-*` скрываются из `list()`, запрещены в HTTP-путях/Destination и старые
временные файлы очищаются; `Destination` проверяет схему, host (включая `Host`-заголовок) и
effective port; `PathNormalizer` отклоняет `%5c`, C0-контролы и traversal; `PropertyName`
валидирует XML NCName/namespace; `PROPPATCH` использует атомарный `update()` для
`AtomicPropertyStoreInterface`.

Поддерживаются заголовки `Depth`, `Overwrite`, `Destination`, `Lock-Token`, `Timeout`, `If` (untagged и tagged списки, `Not`, lock-токены, ETag). Ответы `207 Multi-Status` формируются для `PROPFIND` и `PROPPATCH`. `LOCK` на несуществующем пути создаёт пустой ресурс (lock-null), если включена опция `createLockNullResources`.

## DavServerOptions

[`DavServerOptions`](src/DavServerOptions.php):

| Поле | По умолчанию | Описание |
|------|--------------|----------|
| `basePath` | `''` | Префикс, на котором смонтирован WebDAV (например `/dav`); href в ответах и `Destination` учитывают его. |
| `allowInfinitePropfind` | `false` | Разрешать `PROPFIND Depth: infinity`; иначе `403` с `propfind-finite-depth`. |
| `createLockNullResources` | `true` | Создавать пустой ресурс при `LOCK` несуществующего пути. |
| `defaultLockTimeout` | `3600` | Таймаут блокировки по умолчанию, сек. |
| `maxLockTimeout` | `86400` | Максимальный таймаут блокировки, сек. |

## Ограничения

- Пакет не содержит S3 или иного облачного бэкенда: есть `LocalDavBackend` для локальной ФС, остальные хранилища реализуются через контракты.
- `FileLockStore` и локальный `FileMutex` требуют работающего `flock`; для объектных/сетевых хранилищ без надёжного `flock` используйте `AtomicLockStoreAdapter` с Redis/SQL/распределённым mutex.
- `GET`/`HEAD` для коллекций возвращает `405`.
- Range-запросы и серверная аутентификация не входят в пакет: аутентификацию и авторизацию удобно делать PSR-15 middleware до `DavServer`.
- Lock-токены и dead properties по умолчанию хранятся в памяти процесса; для нескольких воркеров/перезапусков используйте `FileLockStore` (или `AtomicLockStoreAdapter`) и своё `PropertyStoreInterface`.

## Тесты

```bash
make test ARGS="--testsuite=WebDav"
```
