# renesans/http-core

> Пакет входит в монорепозиторий Renesans и не публикуется отдельно в Packagist: подключение — через path-репозиторий `packages/*` корневого `composer.json` (см. [README](../../README.md)) или git-тег монорепозитория `v0.1.0`.

Протокольно-независимый прикладной слой HTTP для Renesans: PSR-15 middleware, роутер, CORS, сжатие ответов, кеш ответов, статические файлы, multipart, Server-Sent Events, версионирование API, сериализация/content negotiation, Problem Details, lifecycle-события, dev-страницы ошибок и maintenance mode.

Пакет не зависит от `renesans/server`, `renesans/event-loop` и `renesans/http2`: его можно использовать в прикладных и тестовых приложениях без запуска сокет-сервера. Транспорт и HTTP/2-сервер вынесены в [`renesans/http-server`](../http-server/README.md), а метапакет [`renesans/http`](../http/README.md) устанавливает оба пакета для обратной совместимости.

Пространство имён: `Renesans\Http`.

## Установка

Пакет не публикуется в Packagist: подключите его через path-репозиторий к клону монорепозитория (`/path/to/renesans` замените на фактический путь). Во внешнем проекте скопируйте блок `repositories` из корневого [`composer.json`](../../composer.json) (там полная карта `options.versions` для линии `0.1.0`) и замените `url` на `/path/to/renesans/packages/*`, либо настройте репозиторий и установите пакет командами:

```bash
composer config repositories.renesans '{"type":"path","url":"/path/to/renesans/packages/*","options":{"symlink":true,"versions":{"renesans/http-core":"0.1.0"}}}'
composer require renesans/http-core:^0.1.0
```

Для транзитивных `renesans/*` добавьте их версии (`0.1.0`) в `options.versions`. Внутри монорепозитория пакет уже подключён.

Если нужен готовый HTTP/1.1 + HTTP/2-сервер, подключите из того же path-репозитория `renesans/http:^0.1.0` или `renesans/http-server:^0.1.0` (он требует `renesans/http-core`; добавьте версию в `options.versions`).

## Зависимости

- `ext-zlib` — **обязательное** расширение PHP (gzip/deflate-сжатие; установка без zlib падает на `composer install`);
- `renesans/http-message` — PSR-7/PSR-17 сообщения;
- `renesans/coroutine` — `Future` в middleware/router и `await` в разрешении результата handler'а;
- `psr/http-message`, `psr/http-server-handler`, `psr/http-server-middleware`, `psr/event-dispatcher`.
- Опционально: `ext-zstd`/`ext-brotli` (кодеки сжатия; при отсутствии исключаются из согласования), `renesans/redis` (Redis-хранилище response-cache), `renesans/observability` (извлечение `trace_id` в `HtmlErrorRenderer`). Опциональные пакеты указаны в `suggest`; жёстких зависимостей нет.
- `renesans/serializer` и `renesans/validation` не требуются: DTO-маппинг и валидация подключаются duck-typing через `BodyMapperInterface`/`PayloadValidatorInterface`.

## Состав

| Пространство имён | Классы |
|---|---|
| `Renesans\Http` | `Router`, `MiddlewareDispatcher`, `StaticFileHandler`, `StaticFileHandlerOptions`, `StreamingBody`, `RequestScopeInterface` |
| `Renesans\Http\Routing` | `ControllerResolver`, `ArgumentResolver`, `ResolvedController`, `BodyMapperInterface`, `PayloadValidatorInterface`, `ServiceResolverInterface`, исключения роутинга |
| `Renesans\Http\Cors` | `CorsMiddleware`, `CorsOptions` |
| `Renesans\Http\Compression` | `AcceptEncoding`, `CompressionAlgorithm`, `CompressionEncoder`, `CompressionOptions`, `CompressedStream`, `ResponseCompressor` |
| `Renesans\Http\Cache` | `ResponseCacheMiddleware`, `ResponseCacheOptions`, `ResponseCacheStoreInterface`, `MemoryResponseCacheStore`, `RedisResponseCacheStore`, `CacheEntry` |
| `Renesans\Http\Multipart` | `MultipartParser`, `MultipartResult`, исключения multipart |
| `Renesans\Http\Sse` | `SseEvent`, `SseResponse` |
| `Renesans\Http\Serialization` | `ContentNegotiator`, `DefaultPayloadNormalizer`, `JsonFormatter`, `CallbackFormatter`, интерфейсы и `SerializationException` |
| `Renesans\Http\Versioning` | `ApiVersion`, `ApiVersionResolver`, `ApiVersionMiddleware`, `DeprecationMiddleware`, `DeprecationHeaders`, `ApiDeprecation` и опции/интерфейсы |
| `Renesans\Http\Error` | `ExceptionMapper`, `ProblemDetails` |
| `Renesans\Http\Exception` | `HttpException` и типовые HTTP-исключения (`400`/`404`/`405`/`406`/`415`/`422`) |
| `Renesans\Http\Dev` | `ErrorRenderer`, `ErrorRendererInterface`, `HtmlErrorRenderer`, `JsonErrorRenderer` |
| `Renesans\Http\Events` | `RequestReceived`, `RequestHandled`, `RequestFailed`, `RequestEvent` |
| `Renesans\Http\Maintenance` | `MaintenanceMiddleware`, `MaintenanceMode`, `MaintenanceOptions` |
| `Renesans\Http\Internal` | Внутренние помощники конвейера: `CallableHandler`, `CallableMiddleware`, `ErrorHandlingHandler`, `MiddlewareHandler`, `RequestContext`, `ResponseResolver`, `RangeStream`, `EmptyStream`, `HttpException` (не публичный API) |

`PushRequest`, `UpgradeContext`, `UpgradeHandlerInterface`, `HttpServerOptions` и весь транспорт относятся к `renesans/http-server`.

## Пример

```php
<?php

declare(strict_types=1);

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Http\Cors\CorsMiddleware;
use Renesans\Http\Cors\CorsOptions;
use Renesans\Http\Message\Response;
use Renesans\Http\Router;

$router = new Router();
$router->get('/health', static fn (): ResponseInterface => new Response(200, ['Content-Type' => 'application/json'], '{"status":"ok"}'));

$dispatcher = new \Renesans\Http\MiddlewareDispatcher($router);
$dispatcher = $dispatcher->withMiddleware(new CorsMiddleware(new CorsOptions(
    allowedOrigins: ['https://app.example.com'],
    allowedMethods: ['GET', 'POST'],
)));
```

Сервер (`Renesans\Http\HttpServer`) подключается из `renesans/http-server` и использует `Router`/middleware как `RequestHandlerInterface`.

`Router` нормализует путь запроса до матчинга: `rawurldecode` выполняется до разбиения на
сегменты (поэтому `%2F` трактуется как `/`), сегменты `.`/`..` схлопываются и не попадают в
значения параметров; method-индекс кэшируется только для allowlist стандартных методов и явно
зарегистрированных маршрутов, неизвестные методы используют `*`-индекс без роста кэша.

## Обратная совместимость

- Namespace `Renesans\Http\...` сохранён для всех классов; FQCN не менялись.
- Пакет не дублирует классы `http-server`; оба используют разные файлы в общем PSR-4 префиксе `Renesans\Http\`.
- Метапакет `renesans/http` (подключается из path-репозитория, версия `^0.1.0`) продолжает предоставлять весь прежний API.

## Тесты

Интеграционные и совместимостные тесты HTTP-слоя лежат в метапакете: `packages/http/tests`.

```bash
./vendor/bin/phpunit packages/http/tests
```
