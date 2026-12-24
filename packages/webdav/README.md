# renesans/webdav

WebDAV Class 2 сервер (RFC 4918) как PSR-15 `RequestHandlerInterface`. Пакет не работает с файлами сам: содержимое и структуру хранит ваш [`DavBackendInterface`](src/DavBackendInterface.php), dead properties — [`PropertyStoreInterface`](src/PropertyStoreInterface.php), блокировки — [`LockStoreInterface`](src/LockStoreInterface.php). По умолчанию для свойств и блокировок используются in-memory хранилища.

Пространство имён: `Renesans\WebDav`.

## Установка

```bash
composer require renesans/webdav
```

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

[`LockStoreInterface`](src/LockStoreInterface.php): `get(string $token): ?Lock`, `save(Lock $lock): void`, `delete(string $token): void`, `all(): list<Lock>`. [`Lock`](src/Lock.php) хранит токен `opaquelocktoken:...`, путь, область (`LockScope` exclusive/shared), глубину `0`/`-1` (infinity), owner XML, timeout и время истечения. [`LockManager`](src/LockManager.php) реализует атомарные проверку конфликтов, установку, обновление и освобождение блокировок через `AtomicLockStoreInterface::transaction()` (реализован `InMemoryLockStore`) для распределённых хранилищ; без него локальные запросы координируются файловой блокировкой (`Internal\FileMutex`, `flock`, по умолчанию в `sys_get_temp_dir()`).

## Поддерживаемые методы

`OPTIONS`, `PROPFIND` (Depth `0`/`1`/`infinity`), `PROPPATCH`, `MKCOL`, `GET`/`HEAD` (ETag, Last-Modified, `If-None-Match`/`If-Modified-Since`), `PUT`, `DELETE`, `COPY`, `MOVE`, `LOCK`/`UNLOCK`.

`COPY`/`MOVE` выполняются через staging-транзакцию (`Internal\TransferTransaction`): копия сначала
пишется во временный путь рядом с назначением и проверяется, существующее назначение переносится
в backup, затем staging заменяет назначение; при ошибке выполняется откат/восстановление, поэтому
сбой не удаляет прежний destination и не теряет исходник.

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

- Пакет не содержит файлового, S3 или иного бэкенда — только протокол и контракты.
- `GET`/`HEAD` для коллекций возвращает `405`.
- Range-запросы и серверная аутентификация не входят в пакет: аутентификацию и авторизацию удобно делать PSR-15 middleware до `DavServer`.
- Lock-токены и dead properties по умолчанию хранятся в памяти процесса; для нескольких воркеров/перезапусков реализуйте свои `LockStoreInterface` и `PropertyStoreInterface`.

## Тесты

```bash
make test ARGS="--testsuite=WebDav"
```
