# WebDAV

Пакет: [`renesans/webdav`](https://github.com/ivlev-dev/renesans/blob/main/packages/webdav/README.md). Реализует WebDAV Class 2 (RFC 4918) как
PSR-15 `RequestHandlerInterface`; файловое хранилище, dead properties и блокировки подключаются
через контракты.

## Подключение

```php
<?php

declare(strict_types=1);

use Psr\Http\Message\StreamInterface;
use Renesans\Http\Message\Stream;
use Renesans\Http\Router;
use Renesans\WebDav\DavBackendInterface;
use Renesans\WebDav\DavResource;
use Renesans\WebDav\DavServer;
use Renesans\WebDav\DavServerOptions;
use Renesans\WebDav\Exceptions\NotFoundException;
use Renesans\WebDav\InMemoryLockStore;
use Renesans\WebDav\InMemoryPropertyStore;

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
    new DavServerOptions(
        basePath: '/dav',
        allowInfinitePropfind: false,
        createLockNullResources: true,
        defaultLockTimeout: 3600,
        maxLockTimeout: 86400,
    ),
);

$router = new Router();
$router->any('/dav', $server);
$router->any('/dav/{path:.*}', $server);
```

`DavServer` можно повесить на префикс как middleware/обработчик: запросы, путь которых начинается с
`basePath`, обслуживаются WebDAV-методами.

## Методы и бэкенд

Поддерживаются `OPTIONS`, `PROPFIND` (`Depth: 0/1/infinity`), `PROPPATCH`, `MKCOL`, `GET`/`HEAD`
(ETag, Last-Modified, условные запросы), `PUT`, `DELETE`, `COPY`, `MOVE`, `LOCK`/`UNLOCK`.
Заголовки: `Depth`, `Overwrite`, `Destination`, `Lock-Token`, `Timeout`, `If`. Ответы `PROPFIND` и
`PROPPATCH` — `207 Multi-Status`.

`DavBackendInterface` работает с нормализованными абсолютными путями (`/docs/report.txt`) и
PSR-7 `StreamInterface`; ошибки бэкенда — наследники `DavException`: `NotFoundException` (404),
`ConflictException` (409), `AccessDeniedException` (403), `PreconditionFailedException` (412),
`LockedException` (423) и др. Бэкенд может выбираться на каждый запрос:

```php
$server = new DavServer(
    static fn ($request): DavBackendInterface => $request->getAttribute('tenant')->storage,
);
```

## Свойства, блокировки и ограничения

- Dead properties — `PropertyStoreInterface` (`get`, `set`, `remove`), `DavProperty` с `PropertyName`
  и `xmlValue`; live-свойства вычисляются сервером, менять `DAV:`-свойства через `PROPPATCH` нельзя (403).
- Блокировки — `LockStoreInterface`, `Lock`, `LockManager`; `LOCK` на несуществующем пути создаёт
  пустой ресурс (lock-null), если `createLockNullResources: true`. Проверка конфликтов и
  установка/обновление/освобождение лока выполняются атомарно: `LockManager` использует
  `AtomicLockStoreInterface::transaction()` (реализован `InMemoryLockStore`) для распределённых
  хранилищ, а без него координирует локальные запросы через файловый mutex (`flock`, по умолчанию
  в `sys_get_temp_dir()`). `Internal\FileMutex` использует per-scope lock-файл с правами `0600`,
  проверкой symlink/inode и coroutine-aware reentrancy; версии до/после обновления могут не делить
  lock-файл — при rolling-деплое не запускайте старые и новые ноды на одном хранилище без общего
  `AtomicLockStoreInterface`.
- **ETag `LocalDavBackend`:** ETag вычисляется из метаданных файла (`dev/ino/size/mtime/ctime`), а
  не из MD5 содержимого (без чтения файла). После обновления старые клиентские ETag-кэши/условные
  запросы могут получить `200` вместо `304` — это ожидаемо; сбросьте кэши или выполните повторный
  `PROPFIND`/`GET`.
- **Лимит загрузки:** `DavServerOptions::$maxUploadBytes` по умолчанию `64 MiB` (67108864);
  `PUT`/`COPY`/`MOVE` большего размера (по `Content-Length` или фактическому потоку через
  `LimitedStream`) дают `413` `PayloadTooLargeException`; `LocalDavBackend` также принимает
  необязательный `maxUploadBytes`. Служебные temp-файлы `.renesans-*` скрыты из `list()` и запрещены
  в HTTP-путях/`Destination`; `Destination` проверяет схему, host и effective port, `PathNormalizer`
  отклоняет `%5c`/C0-контролы/traversal, `PropertyName` валидирует XML NCName/namespace.
- `COPY`/`MOVE` выполняются через staging-транзакцию (`TransferTransaction`): копия сначала
  пишется во временный путь рядом с назначением и проверяется, существующее назначение
  переносится в backup, затем staging атомарно заменяет назначение; при ошибке выполняется
  откат/восстановление, поэтому сбой не удаляет прежний destination и не теряет исходник.
- По умолчанию свойства и блокировки лежат в памяти процесса; для нескольких воркеров/перезапусков
  реализуйте свои `PropertyStoreInterface` и `LockStoreInterface`; для истинной межузловой
  атомарности хранилище блокировок должно реализовать `AtomicLockStoreInterface`.
- `GET`/`HEAD` для коллекций возвращает `405`; Range-запросы и аутентификация не входят в пакет —
  добавьте auth/middleware до `DavServer`.
- **BC-изменения WebDAV:** ETag теперь метаданный (см. выше), `PUT` ограничен `maxUploadBytes`
  (64 MiB по умолчанию, `413`), `Destination`/XML NCName/пути валидируются строже, `PROPPATCH`
  использует `AtomicPropertyStoreInterface::update()` при наличии (иначе прежний fallback), а
  scoped lock-файл `FileMutex` не совместим между старыми и новыми версиями в rolling-деплое.

См. также [`packages/webdav/README.md`](https://github.com/ivlev-dev/renesans/blob/main/packages/webdav/README.md).
