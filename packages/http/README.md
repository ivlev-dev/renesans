# renesans/http

> Пакет входит в монорепозиторий Renesans и не публикуется отдельно в Packagist: подключение — через path-репозиторий `packages/*` корневого `composer.json` (см. [README](../../README.md)) или git-тег монорепозитория `v0.1.0`.

Корутиновый HTTP/1.1 и HTTP/2-сервер для Renesans: PSR-15 middleware, роутер, статические файлы с кешированием и precompressed-сайдкарами, сжатие ответов (`gzip`/`deflate`/`zstd`/`br`), in-memory кеш ответов, WebSocket/произвольный `Upgrade`, потоковые запросы и ответы, Server-Sent Events (`Renesans\Http\Sse`), HTTP/2 Server Push, TLS с ALPN (`h2`/`http/1.1`), h2c (prior knowledge и `Upgrade: h2c`).

Пространство имён: `Renesans\Http`.

> `renesans/http` — метапакет совместимости (`type: metapackage`). Он не содержит классов и устанавливает два пакета:
> - [`renesans/http-core`](../http-core/README.md) — протокольно-независимый прикладной слой: router, PSR-15 middleware, CORS, сжатие, кеш ответов, статические файлы, multipart, SSE, versioning, сериализация, ошибки, lifecycle-события, dev/maintenance.
> - [`renesans/http-server`](../http-server/README.md) — транспорт и сервер: `HttpServer`, `HttpServerOptions`, HTTP/1.1- и HTTP/2-соединения, `UpgradeContext`, `PushRequest`, server internals.
>
> Оба пакета объявляют общий namespace `Renesans\Http\` (PSR-4) без дублирования классов, поэтому все прежние FQCN и публичный API сохранены. Зависимость направлена `http-server -> http-core`; серверный пакет не является зависимостью `http-core`.

## Установка

Пакет не публикуется в Packagist: подключите его через path-репозиторий к клону монорепозитория (`/path/to/renesans` замените на фактический путь). Во внешнем проекте скопируйте блок `repositories` из корневого [`composer.json`](../../composer.json) (там полная карта `options.versions` для линии `0.1.0`) и замените `url` на `/path/to/renesans/packages/*`, либо настройте репозиторий и установите пакет командами:

```bash
composer config repositories.renesans '{"type":"path","url":"/path/to/renesans/packages/*","options":{"symlink":true,"versions":{"renesans/http":"0.1.0"}}}'
composer require renesans/http:^0.1.0
```

Для транзитивных `renesans/*` добавьте их версии (`0.1.0`) в `options.versions`. Внутри монорепозитория пакет уже подключён.

Для приложений, которым нужен только прикладной слой без HTTP-сервера (например, тесты router/middleware), достаточно `renesans/http-core`; для запуска сервера без метапакета — `renesans/http-server` (он подтянет `http-core`). Оба пакета подключаются из того же path-репозитория (добавьте их версии `0.1.0` в `options.versions`): `composer require renesans/http-core:^0.1.0` или `composer require renesans/http-server:^0.1.0`.

## Быстрый старт

```php
<?php

declare(strict_types=1);

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\Http\HttpServer;
use Renesans\Http\HttpServerOptions;
use Renesans\Http\Message\Response;
use Renesans\Http\Router;
use Renesans\Http\StreamingBody;
use function Renesans\Coroutine\async;
use function Renesans\Coroutine\delay;

$loop = new EventLoop();
Loop::set($loop);

$server = new HttpServer(
    '127.0.0.1:8080',
    loop: $loop,
    options: new HttpServerOptions(
        keepAliveTimeout: 15.0,
        maxBodyBytes: 8 * 1024 * 1024,
        http2Enabled: true,
    ),
);

$server->use(static function (ServerRequestInterface $request, RequestHandlerInterface $next): ResponseInterface {
    $response = $next->handle($request->withAttribute('started', microtime(true)));

    return $response->withHeader('X-Powered-By', 'Renesans');
});

$router = new Router();
$router->get('/', static fn (): ResponseInterface => new Response(200, ['Content-Type' => 'text/plain'], 'Hello'));
$router->get('/users/{id:\d+}', static function (ServerRequestInterface $request): ResponseInterface {
    return new Response(200, ['Content-Type' => 'application/json'], json_encode([
        'id' => $request->getAttribute('id'),
    ], JSON_THROW_ON_ERROR));
});
$router->get('/stream', static function (): ResponseInterface {
    $body = new StreamingBody(static function (): Generator {
        for ($i = 1; $i <= 3; $i++) {
            yield "chunk {$i}\n";
            delay(0.1);
        }
    });

    return new Response(200, ['Content-Type' => 'text/plain'], $body);
});

$server->setHandler($router);
$server->start();
echo $server->getAddress(), "\n";

async(static function () use ($server): void {
    delay(1.0);
    $server->stop(1.0);
});

$loop->run();
Loop::reset();
```

## Классы и API

### HttpServer

[`HttpServer`](../http-server/src/HttpServer.php):

```text
new HttpServer(
    string $address = '127.0.0.1:0',
    ?ServerOptions $serverOptions = null,
    ?EventLoop $loop = null,
    ?HttpServerOptions $options = null,
    ?RequestScopeInterface $requestScope = null,
)
```

- `setHandler(callable|RequestHandlerInterface $handler): self` — обработчик запросов. Callable получает `ServerRequestInterface` и может вернуть `ResponseInterface` или `Future<ResponseInterface>`; невалидный результат приводит к `500`. `Router` дополнительно автоматически сериализует массивы/DTO/скаляры в JSON (см. раздел [Сериализация и content negotiation](#сериализация-и-content-negotiation)).
- `use(MiddlewareInterface|callable $middleware): self` — добавляет PSR-15 middleware или callable `fn(ServerRequestInterface $request, RequestHandlerInterface $next)`. Middleware выполняются в порядке регистрации (первый зарегистрированный — внешний). Поддерживаются `Future` и короткое замыкание без вызова `$next`. Эти же middleware выполняются и для HTTP/1.1 `Upgrade`-handshake до ответа `101` (см. раздел [UpgradeContext и WebSocket](#upgradecontext-и-websocket)).
- `setErrorHandler(?callable $handler): self` — обработчик исключений `callable(Throwable $error, ?ServerRequestInterface $request): ResponseInterface|Future`. Возврат не-ответа или исключение внутри обработчика приводят к стандартному `500` (или Problem Details, если включён `setProblemDetails()`).
- `setProblemDetails(bool $enabled = true): self`, `isProblemDetailsEnabled(): bool` — включить JSON Problem Details (`application/problem+json`) для ошибок, включая generic `500`. Маппинг известных исключений (`ValidationException` → `422`, `AuthenticationException` → `401`, `AuthorizationException` → `403`, `NotFoundException` → `404`, `MethodNotAllowedException` → `405` с `Allow`, `HttpException` со статусом) работает и без этого флага. `renesans/application` включает `problem_details` по умолчанию.
- `setErrorDebug(bool $enabled = true): self`, `isErrorDebugEnabled(): bool` — dev-режим Problem Details: добавляет `trace` и `exception`; в production стектрейсы и детали внутренних ошибок не утекают.
- `setRequestScope(?RequestScopeInterface $scope): self`, `getRequestScope(): ?RequestScopeInterface` — граница HTTP-запроса. `RequestScopeInterface::run(callable $callback)` вызывается для каждого HTTP/1.1-запроса (включая каждый запрос keep-alive-соединения), каждого HTTP/2-потока, pushed-потока и upgrade-обработчика; ресурсы освобождаются после ответа или при ошибке. В `renesans/application` по умолчанию используется `ContainerRequestScope`, который делегирует в `Container::withScope()`, поэтому `Scoped`-сервисы не переиспользуются между запросами и потоками.
- `setPushHandler(?callable $handler): self` и alias `onPush(?callable $handler): self` — обработчик HTTP/2 Server Push `callable(ServerRequestInterface $request): iterable<PushRequest>`. Получает основной клиентский HTTP/2-запрос и возвращает `iterable` объектов [`PushRequest`](#pushrequest-и-server-push); `null` очищает обработчик. Подробности в разделе [PushRequest и Server Push](#pushrequest-и-server-push).
- `onUpgrade(string $protocol, callable|UpgradeHandlerInterface $handler): self` — регистрирует обработчик `Upgrade` для протокола (регистронезависимо, например `websocket`). `UpgradeHandlerInterface::handleUpgrade(ServerRequestInterface $request, UpgradeContext $context): ResponseInterface` вызывается внутри общего PSR-15 middleware-конвейера; legacy-callable `function (UpgradeContext $context): void` по-прежнему поддерживается.
- `onWebTransport(callable $handler): self` — регистрирует обработчик `callable(Connection $connection, string $initialData): void` для HTTP/2-соединений, которые должны обслуживаться внешним HTTP/2-стеком (например WebTransport over HTTP/2). Handler вызывается для TLS ALPN `h2` и cleartext prior-knowledge после проверки/чтения client preface; `$initialData` содержит уже буферизованные байты после preface (может быть пустой строкой). Handler получает raw `Connection` и сам крутит его (например `Http2WebTransportServer::serve($connection, $initialData)`). HTTP/1.1-запросы на том же сервере продолжают идти через обычный конвейер, h2c upgrade в этот handler не маршрутизируется (обслуживается встроенным HTTP/2). Пока handler установлен, все HTTP/2-соединения сервера уходят в него: обычные PSR HTTP/2-запросы по h2 одновременно не обслуживаются (это явный взаимоисключающий режим на уровне соединения, а не мультиплексирование PSR HTTP/2 и WebTransport).
- `start(): void` — биндит сокет и запускает accept-watcher (не включает event loop).
- `serve(): void` — `start()` при необходимости и запуск `EventLoop::run()`.
- `stop(?float $timeout = null): void` — graceful shutdown через `TcpServer`.
- `isRunning()`, `getAddress()`, `getHost()`, `getPort()`, `getConnectionCount()`, `getServer(): TcpServer`, `getOptions(): HttpServerOptions`.
- Если handler не задан, возвращается `404 Not Found`.

Сервер поддерживает HTTP/1.1 keep-alive, pipelining (ответы в порядке запросов), `Expect: 100-continue`, `Content-Length` и chunked-тела, абсолютную форму request-target, `OPTIONS *`, HTTP/1.0 (с keep-alive только по явному заголовку). Форма `application/x-www-form-urlencoded` разбирается в `getParsedBody()`, `multipart/form-data` — в `getParsedBody()` и `getUploadedFiles()` (см. [Multipart/form-data](#multipartform-data)), cookies — в `getCookieParams()`.

### HttpServerOptions

[`HttpServerOptions`](../http-server/src/HttpServerOptions.php):

| Опция | По умолчанию | Описание |
|-------|--------------|----------|
| `maxRequestLineBytes` | `8192` | Максимум байт request line; превышение — `414`. |
| `maxHeaderBytes` | `65536` | Максимум суммарного размера заголовков (и `MAX_HEADER_LIST_SIZE` в HTTP/2); превышение — `431`/отказ потока. |
| `maxHeaderCount` | `100` | Максимум количества HTTP/1.1-заголовков; превышение — `431`. |
| `maxBodyBytes` | `16777216` | Максимум тела запроса; превышение по `Content-Length` или в chunked/HTTP/2 — `413`. `0` запрещает непустые тела. |
| `keepAliveTimeout` | `30.0` | Таймаут простоя keep-alive-соединения и ожидания первых данных при определении HTTP/2 preface, сек; `0.0` — без таймаута. |
| `readChunkSize` | `8192` | Размер порции чтения из сокета. |
| `includeDateHeader` | `true` | Автоматически добавлять `Date` к ответам, если его нет. |
| `requestHeaderTimeout` | `10.0` | Таймаут чтения заголовков запроса, сек; `0.0` — без таймаута. |
| `requestBodyTimeout` | `30.0` | Таймаут чтения тела запроса, сек; `0.0` — без таймаута. |
| `maxLeadingEmptyLines` | `8` | Максимум пустых строк перед request line (защита от slowloris); превышение — `400`. |
| `maxMultipartFieldBytes` | `1048576` | Максимум размера одного не-file поля `multipart/form-data` (1 MiB); превышение — `413` (`MultipartLimitExceededException`). `0` снимает отдельный лимит поля. |
| `http2Enabled` | `true` | Включает HTTP/2: ALPN `h2` поверх TLS, h2c prior knowledge и `Upgrade: h2c` на plain TCP. При `false` TLS-соединение с выбранным ALPN `h2` закрывается, а h2c preface обрабатывается как HTTP/1.1 и даёт `505`. |
| `http2MaxConcurrentStreams` | `100` | `SETTINGS_MAX_CONCURRENT_STREAMS`, которое объявляет сервер; лишние потоки отклоняются `REFUSED_STREAM`. |
| `http2MaxFrameSize` | `16384` | `SETTINGS_MAX_FRAME_SIZE` и максимальный принимаемый размер payload фрейма (диапазон `16384..16777215`). |
| `http2InitialWindowSize` | `65535` | `SETTINGS_INITIAL_WINDOW_SIZE` для приёма данных на поток (диапазон `0..2147483647`). |
| `compression` | `new CompressionOptions()` | Настройки сжатия ответов; сжатие включено по умолчанию, отключается через `new CompressionOptions(enabled: false)`. Подробнее — в разделе [Сжатие ответов](#сжатие-ответов). |

Некорректные значения (отрицательные лимиты, неконечные таймауты, выход за диапазоны) отклоняются `InvalidArgumentException`.

### Router

[`Router`](../http-core/src/Router.php) реализует `RequestHandlerInterface`:

- `new Router(RequestHandlerInterface|callable|null $notFoundHandler = null, ?ControllerResolver $controllerResolver = null, ?ArgumentResolver $argumentResolver = null, ?ContentNegotiator $contentNegotiator = null)` — обработчик для несовпавших путей (по умолчанию `404`), а также опциональные резолверы/сериализатор.
- `get/post/put/patch/delete/options/head/any(string $path, $handler, $middleware = []): self`, а также `addRoute(string $method, string $path, $handler, $middleware = [])`, где `ANY`/`*` соответствует любому методу. `$handler` — callable, PSR-15 `RequestHandlerInterface` или контроллер `[ClassName::class, 'method']` (также `[object, 'method']`, `'Class@method'`).
- Параметры пути: `{name}` (сегмент без `/`) и `{name:regex}` — например `/users/{id:\d+}`, вложенные квантификаторы вроде `[A-Z]{2}\d{2}` поддерживаются. Имена параметров, начинающиеся с `_`, зарезервированы и запрещены (`InvalidArgumentException`); top-level параметры не перезаписывают уже установленные атрибуты запроса (кроме собственных `_route`/`_route_params`). Значения декодируются `rawurldecode` и доступны как атрибуты запроса (`$request->getAttribute('id')`), плюс `_route_params` (массив) и `_route` (шаблон маршрута).
- Маршруты проверяются в порядке регистрации — побеждает первый совпавший. Совпадение путей строгое (trailing slash учитывается).
- `HEAD` использует явный `HEAD`/`ANY`-маршрут, иначе fallback на `GET`.
- При совпадении пути, но не метода возвращается `405` с заголовком `Allow`; для `GET` в `Allow` добавляется `HEAD`.
- Callable-обработчики и контроллеры могут возвращать `ResponseInterface`, `Future`, массив/DTO/scalar/`null` (сериализуется через `ContentNegotiator`).

#### Группы, имена и middleware

```php
$router = new Router();

$router->group('/api', function (Router $r): void {
    $r->group('/v1', function (Router $r): void {
        $r->get('/users/{id:\d+}', [UserController::class, 'show'])
            ->name('users.show')
            ->middleware($authMiddleware);
    }, ['namePrefix' => 'v1.', 'middleware' => [$requestIdMiddleware]]);
}, [
    'middleware' => [$corsMiddleware],
    'namePrefix' => 'api.',
]);

$url = $router->route('api.v1.users.show', ['id' => 42, 'page' => 2]); // /api/v1/users/42?page=2
```

- `group(string $prefix, callable(Router): mixed $routes, MiddlewareInterface|callable|array $middleware = [], string $namePrefix = ''): self` — вложенные группы поддерживаются; `$middleware` может быть одним middleware, списком или массивом опций `['middleware' => ..., 'namePrefix' => 'api.' | 'name' | 'as']`.
- `name(string $name): self` — именует последний зарегистрированный маршрут (с учётом `namePrefix` группы); дубликаты отклоняются `InvalidArgumentException`.
- `route(string $name, array $parameters = [], array $query = []): string`, `routeExists(string $name): bool` — генерация URL по имени: параметры пути подставляются с `rawurlencode`, оставшиеся параметры и `$query` уходят в query string (RFC 3986). Неизвестное имя — `RouteNotFoundException` (`404`), пропущенный параметр — `InvalidArgumentException`.
- `middleware(MiddlewareInterface|callable|array ...$middleware): self` или третий аргумент `get()/post()/...` — per-route middleware. Порядок: глобальные middleware сервера → middleware групп (снаружи внутрь) → per-route middleware (в порядке добавления) → handler.
- `throwHttpExceptions(bool $enabled = true): self` — вместо встроенных `text/plain` `404`/`405` бросать `NotFoundException`/`MethodNotAllowedException`, которые error pipeline превращает в Problem Details JSON. `setNotFoundHandler()`/`setMethodNotAllowedHandler()` позволяют вернуть кастомный `ResponseInterface`/callable/массив (JSON) для `404`/`405`.

#### Контроллеры и аргументы

[`ControllerResolver`](../http-core/src/Routing/ControllerResolver.php) и [`ArgumentResolver`](../http-core/src/Routing/ArgumentResolver.php) вынесены в отдельные классы (`Renesans\Http\Routing`):

- Аргументы резолвятся по типам/именам: параметры маршрута (с приведением к `int`/`float`/`bool`/`string`, невалидное значение → `ArgumentResolutionException` `400`), query-параметры, `ServerRequestInterface`/`ServerRequest`, `UriInterface`, сервисы из `ServiceResolverInterface`, DTO из тела запроса.
- DTO: передайте `Renesans\Serializer\RequestMapper` как body mapper и `Renesans\Validation\Validator` как validator (duck-typing по `map()`/`validateOrThrow()`, жёсткой зависимости от этих пакетов у `renesans/http-core` нет):

```php
$router->setBodyMapper(new \Renesans\Serializer\RequestMapper());
$router->setValidator(new \Renesans\Validation\Validator());
$router->setServiceResolver($serviceResolver); // implements Renesans\Http\Routing\ServiceResolverInterface

$router->post('/users', [UserController::class, 'store']);
// public function store(CreateUserDto $dto): array
```

  Ошибка разбора тела → `UnsupportedMediaTypeException` (`415`) или `ArgumentResolutionException` (`400`), ошибка валидации (`ValidationException`, включая `#[Valid]`-вложенные DTO) → `422` Problem Details с полем `errors`. `setControllerResolver()`, `setArgumentResolver()`, `setContentNegotiator()` доступны для точечной настройки; `Renesans\Http\Routing\BodyMapperInterface`/`PayloadValidatorInterface` можно реализовать явно.

### CORS

[`CorsMiddleware`](../http-core/src/Cors/CorsMiddleware.php) и [`CorsOptions`](../http-core/src/Cors/CorsOptions.php) (`Renesans\Http\Cors`):

```php
use Renesans\Http\Cors\CorsMiddleware;
use Renesans\Http\Cors\CorsOptions;

$server->use(new CorsMiddleware(new CorsOptions(
    allowedOrigins: ['https://app.example.com', 'https://*.preview.example.com'],
    allowedMethods: ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],
    allowedHeaders: ['Content-Type', 'Authorization', 'X-Request-Id'],
    exposedHeaders: ['X-Request-Id'],
    allowCredentials: true,
    maxAge: 600,
)));
```

- Опции также можно передать массивом (`allowed_origins`, `allowed_methods`, `allowed_headers`, `exposed_headers`, `allow_credentials`, `max_age`, `preflight_enabled`).
- `allowedOrigins`: `*`, точные origin (`https://app.example.com`) и glob-паттерны (`https://*.example.com`). Комбинация `allowedOrigins: ['*']` с `allowCredentials: true` запрещена — конструктор бросает `InvalidArgumentException` (нужен явный список origins). При `allowCredentials: true` заголовок `Access-Control-Allow-Origin` содержит только конкретный origin из allowlist (не `*`), а неразрешённые origins не получают CORS-заголовков.
- Preflight (`OPTIONS` + `Origin` + `Access-Control-Request-Method`) обрабатывается middleware без вызова handler: `204` с `Access-Control-Allow-Origin/Methods/Headers/Credentials/Max-Age` и `Vary: Origin, Access-Control-Request-Method, Access-Control-Request-Headers`; запрещённый origin/method/header получает `204` без grant-заголовков.
- Обычные запросы с `Origin` получают `Access-Control-Allow-Origin`, `Access-Control-Allow-Credentials`, `Access-Control-Expose-Headers`; `Vary` дополняется `Origin` с сохранением существующих значений. Запросы без `Origin` не изменяются.

### Multipart/form-data

[`MultipartParser`](../http-core/src/Multipart/MultipartParser.php) (`Renesans\Http\Multipart`) разбирает `multipart/form-data` как в HTTP/1.1 (`Content-Length` и `chunked`), так и в HTTP/2, заполняя `ServerRequest::getParsedBody()` и `getUploadedFiles()` (`Renesans\Http\Message\UploadedFile`).

Поддерживается:

- поля и файлы, вложенные имена `field[]`, `field[key]`, `field[key][]`, несколько файлов в одном поле;
- бинарные файлы, `filename`, `Content-Type` части, `filename*` (RFC 5987);
- `filename` очищается от путей (`..\..\evil.bin` → `evil.bin`), управляющие символы и невалидные имена отклоняются;
- лимиты: `maxParts` (по умолчанию `1000`), `maxPartHeaderBytes` (`16384`), `maxFileBytes` (в сервере — `HttpServerOptions::maxBodyBytes`), `maxFieldBytes` (в сервере — `HttpServerOptions::maxMultipartFieldBytes`, по умолчанию 1 MiB); превышение → `MultipartLimitExceededException` (`413`), невалидный payload → `MalformedMultipartException` (`400`). Общий лимит тела `maxBodyBytes` продолжает действовать для всего multipart-запроса.

```php
use Renesans\Http\Multipart\MultipartParser;

$result = (new MultipartParser(maxParts: 100, maxFileBytes: 5 * 1024 * 1024))
    ->parse($contentType, $rawBody);
$fields = $result->getFields();
$files = $result->getFiles(); // UploadedFileInterface (в т.ч. вложенные массивы)
```

Тело запроса при этом остаётся доступным как поток с исходными байтами.

### Сериализация и content negotiation

[`ContentNegotiator`](../http-core/src/Serialization/ContentNegotiator.php) (`Renesans\Http\Serialization`) используется `Router` для автоматической сериализации результатов handler'а: `ResponseInterface` возвращается как есть, а массив/DTO/`JsonSerializable`/scalar/`null` сериализуются по `Accept`.

- JSON (`application/json`, `application/*+json`) работает из коробки без зависимостей: `DefaultPayloadNormalizer` поддерживает массивы, скаляры, `JsonSerializable`, `DateTimeInterface`, enum, `Traversable` и DTO с public-свойствами.
- XML (или другой формат) подключается через `PayloadFormatterInterface`; для полного `Renesans\Serializer` можно передать его `Normalizer` напрямую (duck-typing) и `CallbackFormatter` с `XmlEncoder`:

```php
use Renesans\Http\Serialization\CallbackFormatter;
use Renesans\Http\Serialization\ContentNegotiator;
use Renesans\Serializer\Normalizer;
use Renesans\Serializer\XmlEncoder;

$negotiator = new ContentNegotiator(
    normalizer: new Normalizer(),
    xmlFormatter: new CallbackFormatter('application/xml', static function (mixed $value, callable $normalize): string {
        $normalized = $normalize($value, true);

        return (new XmlEncoder())->encode(is_array($normalized) ? $normalized : ['value' => $normalized], 'response');
    }),
);
$router = new Router(contentNegotiator: $negotiator);
```

- По умолчанию выбирается JSON; учитываются q-веса, `*/*`, `application/*` и `+json`/`+xml`. Если ни один доступный формат не подходит — `NotAcceptableException` (`406` Problem Details).
- Для полного контроля можно реализовать `PayloadNormalizerInterface`/`PayloadFormatterInterface`; зависимости `renesans/serializer` и `renesans/validation` остаются опциональными: для DTO-маппинга/валидации или XML подключите их в приложении из того же path-репозитория (`composer require renesans/serializer:^0.1.0 renesans/validation:^0.1.0`, добавив их версии в `options.versions`).

### Problem Details и ошибки

[`ProblemDetails`](../http-core/src/Error/ProblemDetails.php) и [`ExceptionMapper`](../http-core/src/Error/ExceptionMapper.php) формируют RFC 9457 ответы `application/problem+json` с полями `type` (`about:blank`), `title`, `status`, `detail`, а для валидации — `errors` (field → список сообщений).

Маппинг исключений: `ValidationException` → `422`, `AuthenticationException` → `401`, `AuthorizationException`/`ForbiddenException` → `403`, `NotFoundException`/`RouteNotFoundException` → `404`, `MethodNotAllowedException` → `405` (+ `Allow`), `Renesans\Http\Exception\HttpException`/`HttpExceptionInterface` → статус и заголовки исключения, `UnsupportedMediaTypeException` → `415`, `MalformedPayloadException`/`MappingException` → `400`, прочие → `500` (в production `detail` generic, без сообщения/стектрейса; `setErrorDebug(true)` добавляет детали).

> **BC-изменение `ExceptionMapper`:** framework-исключения маппятся по FQCN allowlist; short-name duck-typing удалён. Чужие исключения только с `getStatusCode()` получают лишь числовой статус (generic title/detail, без проброса `getMessage()`/`getHeaders()`); исключения с тем же именем класса из другого namespace больше не распознаются как framework-исключения.

- Кастомный `setErrorHandler()` сохраняет приоритет и получает актуальный запрос; ответ затем проходит пост-обработку внешних middleware (security headers, session, tracing и т.д.).
- `setProblemDetails(true)` включает Problem Details для generic `500`; без флага `500` остаётся `text/plain` (`Internal Server Error`) для обратной совместимости, если клиент не запросил JSON через `Accept`.
- В production `detail` generic `500` не содержит сообщения/стектрейса; `setErrorDebug(true)` (или `http.error_debug`/`app.debug` в `HttpKernel`) добавляет `trace` и `exception`.
- `Router::throwHttpExceptions()` превращает `404`/`405` в Problem Details; `setNotFoundHandler()`/`setMethodNotAllowedHandler()` дают кастомный JSON.

### StaticFileHandler

[`StaticFileHandler`](../http-core/src/StaticFileHandler.php) — раздача файлов из каталога:

```text
new StaticFileHandler(
    string $rootDirectory,
    ?RequestHandlerInterface $fallback = null,
    string $indexFile = 'index.html',
    ?StaticFileHandlerOptions $options = null,
)
```

- Обслуживает `GET` и `HEAD`; для остальных методов вызывает `fallback` или возвращает `405` с `Allow: GET, HEAD`.
- Каталог заменяется на `indexFile`, для файлов отдаются `Content-Type` (по расширению, иначе `application/octet-stream`), `X-Content-Type-Options: nosniff` (новый дефолт; отключается `nosniff: false`), `Content-Length`, `Last-Modified`, `ETag`, `Accept-Ranges: bytes`, `Vary: Accept-Encoding` (если включено `varyAcceptEncoding`) и `Cache-Control` (по умолчанию `public, max-age=3600`).
- Поддерживает условные запросы `If-None-Match` (включая `*` и weak-теги) и `If-Modified-Since` (`304` с `ETag`, `Last-Modified`, `Cache-Control`, `Vary` и, для precompressed-варианта, `Content-Encoding`), а также одиночный `Range: bytes=...` (`206`, `Content-Range`; невалидный диапазон — `416`). Множественные диапазоны не поддерживаются и отдаются как полный файл. `Range` обслуживается только для identity-варианта: precompressed-сайдкар при наличии `Range` не выбирается.
- Автоматически отдаёт precompressed-сайдкары `<файл>.br`, `<файл>.zst`, `<файл>.gz` (с `Content-Encoding: br`/`zstd`/`gzip` и собственным `ETag`), если `Accept-Encoding` клиента их допускает и сайдкар не старше исходного файла; выбирается наиболее приоритетная по `Accept-Encoding` и `precompressedEncodings` кодировка. Если сайдкара нет, файл может сжиматься на лету штатным серверным сжатием.
- Защита от path traversal: `..`, обратные слэши, NUL, `//`, выход symlink за корень отклоняются (`404`); отсутствующий файл уходит в `fallback` или `404`. Ответы `404`, `405`, `416` получают `Cache-Control` из `errorCacheControl` (по умолчанию `no-store`).
- Тело файла читается потоково (`Stream`/`RangeStream`), без загрузки целиком в память.
- Типичное подключение: `$server->setHandler(new StaticFileHandler(__DIR__ . '/public', $router));` — статика отдаётся из каталога, остальное уходит в роутер.

#### StaticFileHandlerOptions

[`StaticFileHandlerOptions`](../http-core/src/StaticFileHandlerOptions.php) — четвёртый опциональный параметр `StaticFileHandler`:

| Опция | По умолчанию | Описание |
|-------|--------------|----------|
| `maxAge` | `3600` | Значение `max-age` в `Cache-Control`, сек; не может быть отрицательным. |
| `public` | `true` | Добавлять директиву `public` (если не задан `private`). |
| `private` | `false` | Добавлять `private` вместо `public`. |
| `immutable` | `false` | Добавлять `immutable`. |
| `noCache` | `false` | `Cache-Control: no-cache` (имеет приоритет над `maxAge`/`public`/`private`; `noStore` важнее). |
| `noStore` | `false` | `Cache-Control: no-store`. |
| `staleWhileRevalidate` | `null` | Добавлять `stale-while-revalidate=<секунды>`, если задано. |
| `extraCacheControl` | `[]` | Дополнительные директивы `Cache-Control`; дубликаты по имени игнорируются. |
| `etag` | `true` | Отдавать `ETag` и участвовать в `If-None-Match`. |
| `lastModified` | `true` | Отдавать `Last-Modified` и участвовать в `If-Modified-Since`. |
| `conditionalRequests` | `true` | Включить обработку условных запросов (`304`). |
| `varyAcceptEncoding` | `true` | Добавлять `Vary: Accept-Encoding`. |
| `servePrecompressed` | `true` | Отдавать precompressed-сайдкары `.br`/`.zst`/`.gz`. |
| `precompressedEncodings` | `['br', 'zstd', 'gzip']` | Разрешённые и приоритетные кодировки сайдкаров; `deflate` не поддерживается. |
| `errorCacheControl` | `'no-store'` | Значение `Cache-Control` для `404`/`405`/`416`; пустая строка отключает заголовок. |
| `nosniff` | `true` | Добавлять `X-Content-Type-Options: nosniff` к файлам, precompressed- и `304`-ответам; `false` — явный opt-out. |

```php
<?php

declare(strict_types=1);

use Renesans\Http\StaticFileHandler;
use Renesans\Http\StaticFileHandlerOptions;

$static = new StaticFileHandler(
    __DIR__ . '/public',
    options: new StaticFileHandlerOptions(
        maxAge: 31536000,
        immutable: true,
        staleWhileRevalidate: 60,
        servePrecompressed: true,
    ),
);
```

### PushRequest и Server Push

[`PushRequest`](../http-server/src/PushRequest.php) описывает ресурс, который сервер отправит клиенту через HTTP/2 `PUSH_PROMISE`:

```text
new PushRequest(
    string $path,
    string $method = 'GET',
    array $headers = [],
)
```

- `$path` начинается с `/` и не содержит управляющих символов, пробелов и `#`; иначе `InvalidArgumentException`.
- `$method` — только `GET` или `HEAD` (без учёта регистра, нормализуется к верхнему регистру); иначе `InvalidArgumentException`.
- `$headers` — `array<string, string|list<string>>`; имена приводятся к нижнему регистру и валидируются как HTTP-token, значения не могут содержать NUL/CR/LF; дубликаты имён объединяются в список. Невалидные имена/значения отклоняются `InvalidArgumentException`.
- Псевдозаголовки запроса (`:method`, `:scheme`, `:authority`, `:path`) формируются сервером: метод и путь из `PushRequest`, схема и authority — из основного запроса.

Серверный push включается через `setPushHandler()` (alias `onPush()`):

```php
<?php

declare(strict_types=1);

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Http\HttpServer;
use Renesans\Http\Message\Response;
use Renesans\Http\PushRequest;

/** @var HttpServer $server */
$server->setPushHandler(static function (ServerRequestInterface $request): iterable {
    if ($request->getUri()->getPath() !== '/index') {
        return [];
    }

    return [
        new PushRequest('/style.css?v=1', 'GET', ['X-Push' => 'yes']),
        new PushRequest('/script.js', 'GET'),
    ];
});

$server->setHandler(static function (ServerRequestInterface $request): ResponseInterface {
    $path = $request->getUri()->getPath();

    return new Response(200, ['Content-Type' => 'text/plain'], 'body:' . $path);
});
```

Поведение:

- Обработчик push вызывается только для основных клиентских HTTP/2-запросов (не для pushed-потоков) и не рекурсивно; для HTTP/1.1 не вызывается.
- Учитывается `SETTINGS_ENABLE_PUSH` клиента (в том числе изменения в `SETTINGS`): при `0` push-промисы не отправляются, а push-обработчик не вызывается.
- Для каждого `PushRequest` сервер выделяет чётный stream ID (`2`, `4`, ...), отправляет `PUSH_PROMISE` с флагом `END_HEADERS` и без `END_STREAM` (при больших блоках заголовков — с `CONTINUATION`) и затем обслуживает pushed-запрос обычным handler'ом и middleware с версией протокола `2.0`.
- Соблюдаются flow control и лимит `http2MaxConcurrentStreams`; `RST_STREAM` от клиента отменяет push, `GOAWAY` закрывает соединение по обычным правилам.
- Ошибка dispatch pushed-запроса (исключение handler'а/error handler'а) даёт pushed-ответ `500`; исключение или невалидный результат самого push-обработчика (в том числе элемент iterable, не являющийся `PushRequest`) безопасно игнорируются и не ломают основной запрос.
- Push работает как при h2c (prior knowledge и `Upgrade: h2c`), так и поверх TLS с ALPN `h2`.
- Сервер по-прежнему не принимает `PUSH_PROMISE` от клиента (ошибка `PROTOCOL_ERROR`) и объявляет в своих `SETTINGS` `ENABLE_PUSH=0`.

### MiddlewareDispatcher

[`MiddlewareDispatcher`](../http-core/src/MiddlewareDispatcher.php) — самостоятельный PSR-15-конвейер: `new MiddlewareDispatcher($handler)`, `withMiddleware(...$middleware): self` (переданные middleware становятся внешними и выполняются первыми), `withAddedMiddleware($middleware): self` (добавляет в конец цепочки, ближе к handler). Методы `with*` возвращают новый экземпляр. `handle()` поддерживает callable-middleware/handler и `Future`.

### UpgradeContext и WebSocket

Upgrade-handshake проходит через тот же набор глобальных middleware сервера, что и обычный HTTP-запрос (outermost — первый зарегистрированный через `use()`), но до `101` и без маршрутизации `Router` (per-route/group middleware `Router` к handshake не применяются — регистрируйте нужные проверки глобально через `HttpServer::use()`):

1. middleware pre-processing (`SessionMiddleware`, `AuthMiddleware`, `CsrfMiddleware`, `RateLimitMiddleware`, request-id, tracing, ...);
2. terminal upgrade-обработчик/`UpgradeHandlerInterface` (для WebSocket — проверка handshake, `Origin`, `onHandshake`);
3. middleware post-processing ответа (security headers, `Set-Cookie`, `X-Request-Id`, `traceparent`, `RateLimit-*` и т.п.);
4. отправка итогового ответа. При статусе `101` соединение передаётся обработчику; при любом другом статусе ответ отправляется с `Connection: close`, а соединение закрывается.

Middleware может отклонить handshake обычным `Response` (`401`/`403`/`429`/...): тогда `101` не отправляется, upgrade-обработчик не вызывается, соединение закрывается. Для `GET`-handshake `CsrfMiddleware` не блокирует запрос (GET — безопасный метод), `RateLimitMiddleware` расходует лимит до `101`, а `SessionMiddleware`/`AuthMiddleware` видят handshake как обычный запрос и сохраняют сессию/куки в ответе (включая `101`). Изменённые middleware заголовки и атрибуты запроса (`Session`, `AuthContext`, `CsrfToken`, `Span`, `request_id`, ...) доступны обработчику через `$request`/`$context->getRequest()` и затем в `WebSocketConnection::getRequest()`.

Новый middleware-aware обработчик реализует [`UpgradeHandlerInterface`](../http-server/src/UpgradeHandlerInterface.php) и возвращает ответ; `afterUpgrade()` регистрирует продолжение, выполняемое после отправки `101` в том же request scope:

```php
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Http\Message\Response;
use Renesans\Http\UpgradeContext;
use Renesans\Http\UpgradeHandlerInterface;

$server->onUpgrade('custom', new class () implements UpgradeHandlerInterface {
    public function handleUpgrade(ServerRequestInterface $request, UpgradeContext $context): ResponseInterface
    {
        // middleware уже выполнили auth/rate-limit, request содержит их атрибуты/заголовки
        $context->afterUpgrade(static function (\Renesans\Server\Connection $connection) use ($request): void {
            // соединение передано протоколу; выполняется в request scope
        });

        return new Response(101, ['Upgrade' => 'custom', 'Connection' => 'Upgrade']);
    }
});
```

Legacy-обработчик (`callable(UpgradeContext): void`) полностью совместим: глобальные middleware также выполняются до его вызова, `$context->getRequest()` содержит изменения middleware, а headers пост-обработки middleware применяются к ответу при `$context->accept($response)`. Ограничение legacy-режима: `accept()` отправляет ответ синхронно внутри обработчика (а не после его возврата), поэтому для протоколов с длительным владением соединением (WebSocket) предпочтителен `UpgradeHandlerInterface`; ответ `101` всё равно получает заголовки middleware. Если middleware отклонил legacy-upgrade до обработчика, отправляется его ответ и соединение закрывается.

```php
use Renesans\Http\UpgradeContext;

$server->onUpgrade('websocket', static function (UpgradeContext $context): void {
    $key = $context->getRequest()->getHeaderLine('Sec-WebSocket-Key');
    $accept = base64_encode(sha1($key . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));

    $context->accept(new Response(101, [
        'Upgrade' => 'websocket',
        'Connection' => 'Upgrade',
        'Sec-WebSocket-Accept' => $accept,
    ]));

    $connection = $context->getConnection();
    $data = $context->getBufferedData();
});
```

[`UpgradeContext`](../http-server/src/UpgradeContext.php):

- `getRequest(): ServerRequestInterface`, `getConnection(): Connection`, `getBufferedData(): string` — байты, уже прочитанные после заголовков запроса (начало WebSocket-кадра и т.п.).
- `accept(ResponseInterface $response): void` — legacy-отправка ответа (обычно `101`); повторный вызов бросает `LogicException`. Заголовки пост-обработки middleware (кроме transport/`Content-*`/`Upgrade`/`Sec-WebSocket-*`) добавляются к ответу.
- `isAccepted(): bool` — был ли отправлен ответ через `accept()`.
- `afterUpgrade(callable(Connection): void $callback): void` — для `UpgradeHandlerInterface`: callback после успешной отправки `101`, в том же request scope.

Upgrade срабатывает только если в `Connection` есть токен `upgrade` и протокол из `Upgrade` зарегистрирован через `onUpgrade()`. Если обработчик не зарегистрирован, запрос идёт в обычный handler (включая middleware). Исключения middleware/handler'а перехватываются error boundary и проходят через error handler/Problem Details; внешние middleware применяют пост-обработку к ответу ошибки. Если legacy-обработчик бросил исключение и `accept()` не вызывался, отправляется ответ ошибки, иначе соединение закрывается.

Request scope (`RequestScopeInterface::run()`) охватывает middleware, handshake-ответ и `afterUpgrade`-продолжение (то есть для WebSocket — время жизни соединения), как и раньше для upgrade-обработчика. События жизненного цикла `RequestReceived`/`RequestHandled`/`RequestFailed` для upgrade-handshake **не публикуются**: они относятся к обычным HTTP-запросам (HTTP/1.1/HTTP/2), а долгоживущее WebSocket-соединение не является завершённым HTTP-запросом; исключения при этом всё равно доходят до error handler, а middleware выполняются полностью. HTTP/2 (`h2`) не затрагивается: upgrade-события HTTP/1.1 `Upgrade` к нему не применяются, h2c-upgrade имеет собственную обработку.

### StreamingBody

[`StreamingBody`](../http-core/src/StreamingBody.php) — обёртка `StreamInterface` для потоковой отдачи ответа без буферизации:

```text
new StreamingBody(StreamInterface|resource|callable|iterable $source)
```

Источник может быть:

- `StreamInterface` — делегирование напрямую;
- ресурс потока — чтение через `fread`;
- callable — вызывается лениво при первом чтении и может вернуть `StreamInterface`, ресурс, `Traversable`, строку, скалярное значение/Stringable, `null`/`false` (пустое тело);
- `iterable`/`Traversable` — поток строковых чанков (генератор, `Iterator`); чанки отдаются по мере итерации.

`StreamingBody` не seekable и не writable (если только это не делегат), `getSize()` возвращает `null` для генераторов/труб, `getMetadata()` сообщает `stream_type: streaming`. Любая ошибка чтения источника прерывает соединение, не завершая chunked-поток.

## Server-Sent Events (SSE)

[`SseEvent`](../http-core/src/Sse/SseEvent.php) и [`SseResponse`](../http-core/src/Sse/SseResponse.php) формируют
`text/event-stream`-ответ поверх [`StreamingBody`](#streamingbody) без буферизации:

```php
use Renesans\Http\Sse\SseEvent;
use Renesans\Http\Sse\SseResponse;
use function Renesans\Coroutine\delay;

$response = SseResponse::create(static function (): Generator {
    yield SseEvent::message('connected', event: 'open');
    foreach ([1, 2, 3] as $n) {
        delay(1.0);
        yield SseEvent::json(['n' => $n], event: 'tick', id: (string) $n);
    }
    yield SseEvent::comment('done');
});
```

По умолчанию выставляются `Content-Type: text/event-stream`, `Cache-Control: no-cache`,
`X-Accel-Buffering: no`; свои заголовки передаются вторым аргументом. `SseEvent` поддерживает
`data`/`id`/`event`/`retry`/`comment`, многострочные `data` и `SseEvent::json()`; `format()`
завершает кадр пустой строкой. `SseResponse::fromRequest()` — вариант фабрики с запросом,
`lastEventId($request)` читает и обрезает `Last-Event-ID`, `encode()` принимает `iterable` или
ленивый `callable(): iterable` из `SseEvent`/строк. Работает в HTTP/1.1 (chunked) и HTTP/2;
`text/event-stream` не сжимается (`ResponseCompressor` пропускает его, чтобы не буферизовать
поток). WebTransport/HTTP/3 и WebTransport over HTTP/2 реализованы в [`renesans/quic`](../quic/README.md) (draft-17 и draft-16 с capsules на одном CONNECT stream), но `HttpServer` работает только с HTTP/1.1/HTTP/2, не с HTTP/3/WebTransport. Для WebTransport over HTTP/2 предусмотрен хук `HttpServer::onWebTransport(callable $handler)`: handler `callable(Connection $connection, string $initialData)` вызывается для TLS ALPN `h2` и cleartext prior-knowledge после проверки/чтения preface с уже буферизованным остатком и должен сам запустить свой HTTP/2-стек (например `Http2WebTransportServer::serve($connection, $initialData)`). Пока хук установлен, все HTTP/2-соединения этого `HttpServer` уходят в handler: обычные PSR HTTP/2-запросы по h2 одновременно не обслуживаются (HTTP/1.1 и h2c upgrade работают как раньше, h2c upgrade в WebTransport handler не маршрутизируется).

## Потоковые запросы и ответы

- Тело входящего запроса доступно как `StreamInterface` и читается инкрементально прямо в handler: `$chunk = $request->getBody()->read(8192)`. Чанки приходят по мере сети; для chunked-запросов trailers вычитываются при достижении конца тела. Если handler не дочитал тело, сервер вычитает остаток после отправки ответа (для keep-alive) или закрывает соединение.
- Потоковый ответ: верните `Response` с телом `StreamingBody` или любым `StreamInterface` с неизвестным размером (`getSize() === null`). В HTTP/1.1 такой ответ передаётся `Transfer-Encoding: chunked` (для HTTP/1.0 — raw-телом с закрытием соединения), в HTTP/2 — `DATA`-фреймами с учётом flow control.
- Небольшие ответы с известным размером (≤ 64 KiB) отправляются одним буфером с автоматическим `Content-Length`.
- Для `HEAD`, `204`, `304` тело не передаётся; для `HEAD` может сохраняться `Content-Length`. Если клиент оборвал поток, сервер закрывает соединение.
- В HTTP/2 запросы обрабатываются конкурентно: каждый поток исполняется в отдельной корутине, тело потока тоже потоковое (`read()` получает чанки до `END_STREAM`). Ответы идут `HEADERS`/`DATA`-фреймами с разбиением по `http2MaxFrameSize` и соблюдением окон flow control; последовательные `DATA`-фреймы порции ответа батчатся в одну запись.
- Приём тела запроса в HTTP/2 использует обратное давление: `WINDOW_UPDATE` (connection и stream) возвращается только по мере потребления данных приложением (`read()`/`drain()`/`close()`), накопленные кредиты объединяются (порог 16 КБ) и ограничены watermark'ами непрочитанного буфера; если приложение не читает тело, кредит не возвращается и окно не растёт. Буфер тела использует индекс головы без `array_shift`.
- Потоковые ответы поддерживают серверное сжатие: `ResponseCompressor` оборачивает тело в `CompressedStream`, сжимая чанки инкрементально, и не отправляет `Content-Length`. Если поток завершился раньше `minSize` байт, сжатие не применяется.

## Сжатие ответов

Сервер сжимает ответы автоматически в сериализаторе (`ResponseCompressor::transform()` вызывается после middleware и handler'а, поэтому `HEAD` и статусы учитываются уже для готового ответа). Включается настройкой `HttpServerOptions::compression`, по умолчанию `new CompressionOptions()` — сжатие включено; отключить можно `new CompressionOptions(enabled: false)`.

Пространство имён: `Renesans\Http\Compression`. Классы:

- [`CompressionAlgorithm`](../http-core/src/Compression/CompressionAlgorithm.php) — enum кодировок `gzip`, `deflate`, `zstd`, `br`; `fromToken()` понимает `x-gzip` как `gzip`, `token()` возвращает токен.
- [`CompressionOptions`](../http-core/src/Compression/CompressionOptions.php) — параметры сжатия.
- [`AcceptEncoding`](../http-core/src/Compression/AcceptEncoding.php) — разбор `Accept-Encoding` (q-значения, `*`, алиасы, приоритеты) и переговоры кодировки.
- [`CompressionEncoder`](../http-core/src/Compression/CompressionEncoder.php) — потоковый кодировщик (`encode`/`finish`/`close`, `encodeAll`).
- [`CompressedStream`](../http-core/src/Compression/CompressedStream.php) — `StreamInterface`-обёртка, сжимающая исходный поток на лету.
- [`ResponseCompressor`](../http-core/src/Compression/ResponseCompressor.php) — выбор кодировки и преобразование ответа (`Content-Encoding`, `Vary`, ослабление `ETag`, пересчёт `Content-Length` и потоковая обёртка тела).

[`CompressionOptions`](../http-core/src/Compression/CompressionOptions.php):

| Параметр | По умолчанию | Описание |
|----------|--------------|----------|
| `enabled` | `true` | Включает серверное сжатие ответов. |
| `algorithms` | `['zstd', 'br', 'gzip', 'deflate']` | Поддерживаемые кодировки в порядке приоритета сервера (при равных q-весах клиента выбирается более ранняя). |
| `gzipLevel` | `6` | Уровень gzip, `1..9`. |
| `deflateLevel` | `6` | Уровень deflate, `1..9`. |
| `zstdLevel` | `3` | Уровень zstd, `1..22`. |
| `brotliLevel` | `4` | Уровень brotli, `0..11`. |
| `minSize` | `1024` | Минимальный размер тела в байтах для сжатия (неотрицательный). |
| `compressibleTypes` | `text/*`, `application/json`, `application/*+json`, `application/javascript`, `application/x-javascript`, `application/xml`, `application/*+xml`, `application/xhtml+xml`, `application/wasm`, `application/x-www-form-urlencoded`, `image/svg+xml`, `font/ttf`, `font/otf` | MIME-шаблоны (с `*`), которые сжимаются; расширение проверяется по `Content-Type` без параметров. |
| `addVary` | `true` | Добавлять/дополнять `Vary: Accept-Encoding` у сжатого ответа (без дублирования, с учётом существующего `Vary`). |
| `weakEtag` | `true` | Ослаблять сильный `ETag` (`"..."` → `W/"..."`) при сжатии ответа. |

Некорректные уровни, отрицательный `minSize`, пустой или неизвестный список кодировок, дубликаты и невалидные MIME-шаблоны отклоняются `InvalidArgumentException`.

Поведение:

- Переговоры учитывают `Accept-Encoding` со значениями q (`gzip;q=0.5, br;q=1.0`), `*`, `x-gzip` и `q=0` (исключение кодировки); без заголовка или с `identity` ответ не сжимается. При равном q побеждает кодировка, раньше указанная в `algorithms`.
- Не сжимаются: `HEAD`, ответы `1xx`/`204`/`205`/`206`/`304`, уже имеющие `Content-Encoding`, ответы с `Content-Range`, с `Cache-Control: no-transform`, с не-сжимаемым или отсутствующим `Content-Type`, пустые тела и тела меньше `minSize`.
- Для ответов с известным размером до 64 KiB тело сжимается целиком, выставляются `Content-Encoding`, `Content-Length` сжатого тела (и `Transfer-Encoding` удаляется); для больших известных и потоковых тел тело оборачивается в `CompressedStream` с потоковым сжатием без `Content-Length`.
- У сжатого ответа обновляются `Content-Encoding`, `Content-Length` (для буферизованных), при необходимости `Vary: Accept-Encoding` и `ETag` (ослабляется).
- Работает для HTTP/1.1 (включая chunked-потоковые ответы) и HTTP/2, в том числе для `StreamingBody`.
- Для статики precompressed-сайдкары `.br`/`.zst`/`.gz` обрабатывает `StaticFileHandler` до сериализатора; уже сжатый ответ с `Content-Encoding` сервер повторно не сжимает. Если сайдкара нет, статика сжимается штатным серверным сжатием.

Пример настройки:

```php
<?php

declare(strict_types=1);

use Renesans\Http\Compression\CompressionOptions;
use Renesans\Http\HttpServerOptions;

$options = new HttpServerOptions(
    compression: new CompressionOptions(
        algorithms: ['br', 'zstd', 'gzip'],
        brotliLevel: 5,
        minSize: 2048,
        compressibleTypes: ['text/*', 'application/json', 'application/*+json'],
    ),
);
```

## Кеширование ответов

Пакет предоставляет in-memory кеш HTTP-ответов уровня приложения через PSR-15 middleware. Пространство имён: `Renesans\Http\Cache`. Классы:

- [`ResponseCacheMiddleware`](../http-core/src/Cache/ResponseCacheMiddleware.php) — middleware, реализующий `MiddlewareInterface`; конструктор `new ResponseCacheMiddleware(?ResponseCacheOptions $options = null, ?ResponseCacheStoreInterface $store = null)`.
- [`ResponseCacheOptions`](../http-core/src/Cache/ResponseCacheOptions.php) — параметры кеширования.
- [`ResponseCacheStoreInterface`](../http-core/src/Cache/ResponseCacheStoreInterface.php) — заменяемое хранилище response-cache: `get`, `put`, `clear`, `removeWhere`, `count`, `getEvictionCount`, `getExpiredCount`.
- [`MemoryResponseCacheStore`](../http-core/src/Cache/MemoryResponseCacheStore.php) — in-memory хранилище с бакетами по базовому ключу, учётом `Vary`, истечением TTL и O(1) LRU-вытеснением (двусвязный список + map узлов; обращение через `get` обновляет recency, вытесняется хвост).
- [`RedisResponseCacheStore`](../http-core/src/Cache/RedisResponseCacheStore.php) — Redis-backed хранилище для нескольких воркеров: конструктор `new RedisResponseCacheStore(RedisClient $redis, string $prefix = 'renesans:http:cache:')`. Бакеты `Vary` лежат в `<prefix>bucket:<sha256(baseKey)>`, LRU/счётчик — в zset `<prefix>lru`; `get`/`put` обновляют LRU, `maxEntries` ограничивает общее число представлений, `removeWhere`/`clear` используют `SCAN`. Требует корутину (как и команды `RedisClient`); обновления бакета — read-modify-write (last-writer-wins при конкурентной записи одного baseKey), счётчики `expired`/`evictions` — локальные для экземпляра. Redis-адаптер размещён в `renesans/http-core` как опциональная интеграция: `renesans/redis` указан в `suggest` (пакет `redis` в свою очередь зависит только от `coroutine`/`event-loop` — цикла нет); HTTP-пакет не требует `renesans/redis`, `renesans/cache` или ORM.
- [`CacheEntry`](../http-core/src/Cache/CacheEntry.php) — запись кеша (ключ, метод, схема, authority, путь, target, `Vary`, статус, заголовки, тело, `storedAt`, `expiresAt`).

[`ResponseCacheOptions`](../http-core/src/Cache/ResponseCacheOptions.php):

| Параметр | По умолчанию | Описание |
|----------|--------------|----------|
| `defaultTtl` | `60` | TTL записей по умолчанию, секунды (int/float, неотрицательный). |
| `cacheableStatuses` | `[200, 203, 204, 300, 301, 404, 410]` | Кэшируемые статусы (100..599, дубликаты убираются). |
| `cacheableMethods` | `['GET', 'HEAD']` | Кэшируемые методы; остальные дают `BYPASS`. |
| `maxEntries` | `1000` | Максимум записей в хранилище; при переполнении вытесняется самая старая запись. |
| `maxBodyBytes` | `1048576` | Максимальный размер тела для кеширования; тела больше лимита не кешируются. |
| `respectCacheControl` | `true` | Учитывать заголовки `Cache-Control` запроса и ответа. |
| `requireExplicitCacheability` | `true` | Кешировать ответ только при явном `public`, `max-age` или `s-maxage` в `Cache-Control` ответа; без них — `MISS` без сохранения. `false` возвращает прежнее поведение (кешировать по `defaultTtl`/`ttl`). |
| `bypassWithAuthorization` | `true` | Не кешировать и не отдавать из кеша запросы с непустым `Authorization` (`BYPASS`). |
| `bypassWithCookie` | `true` | То же для запросов с `Cookie`/cookie-параметрами (`BYPASS`). |
| `addXCacheHeader` | `true` | Добавлять заголовок `X-Cache` со значением `HIT`/`MISS`/`BYPASS`. |
| `xCacheHeader` | `null` | Явное переопределение `addXCacheHeader` (если задано, имеет приоритет). |
| `xCacheHeaderName` | `'X-Cache'` | Имя заголовка статуса кеша (должно быть валидным HTTP-token). |
| `ttl` | `null` | Явный TTL записей; если `null`, используется `defaultTtl`. |

Некорректные значения отклоняются `InvalidArgumentException` (отрицательный/неконечный TTL, пустые списки статусов/методов, статусы вне 100..599, невалидное имя `X-Cache`).

Поведение:

- Ключ записи — `METHOD scheme://authority/path?query` (схема и authority нормализуются в нижний регистр, пустые схема/authority дополняются `http` и `Host`). Заголовки `Vary` из ответа разделяют представления: значения запроса нормализуются (нижний регистр, схлопывание пробелов), `Vary: *` не кешируется.
- При промахе ответ кешируется, если статус входит в `cacheableStatuses`, метод разрешён, `Vary` не `*`, тело имеет известный размер (`StreamInterface::getSize() !== null`) и укладывается в `maxBodyBytes`, TTL больше нуля и (при `requireExplicitCacheability: true`, по умолчанию) ответ содержит явный `public`/`max-age`/`s-maxage`. Потоковые тела с неизвестным размером, тела сверх лимита и ответы без явной cacheability не кешируются. **BC:** раньше ответ без `Cache-Control` кешировался по `defaultTtl`; теперь для этого явно задайте `requireExplicitCacheability: false` или добавьте `Cache-Control: public, max-age=...`.
- При `respectCacheControl: true` учитываются `Cache-Control` ответа: `no-store`, `private`, `no-cache` запрещают кеширование; `s-maxage` (приоритетно) или `max-age` переопределяют TTL (валидное целое число секунд, `max-age=0` не кешируется); невалидное значение `max-age` — ответ не кешируется. Также запросы с `Cache-Control: no-store`/`no-cache` получают `BYPASS`.
- По умолчанию запросы с `Authorization` или `Cookie` обходят кеш (`BYPASS`), не читая и не записывая хранилище; это отключается опциями `bypassWithAuthorization: false` / `bypassWithCookie: false`.
- `X-Cache` (`xCacheHeaderName`) выставляется для каждого ответа: `HIT` — отдан из кеша, `MISS` — обработан handler'ом (в том числе если ответ не подлежит кешированию), `BYPASS` — метод/авторизация/cookie/Cache-Control запроса обошли кеш. В кешируемые заголовки `X-Cache` не сохраняется и перезаписывается при выдаче. Отключается `addXCacheHeader: false` или `xCacheHeader: false`.
- Ответы из кеша возвращаются с независимым потоком тела; заголовки и версия протокола восстанавливаются из записи.
- Публичные методы управления: `clear(): void` — очистить хранилище; `invalidate(string $uri, ?string $method = null, ?string $host = null, ?string $scheme = null): int` — удалить подходящие записи (по пути/URI, опционально методу, host и схеме), возвращает число удалённых; `getStats()` и alias `stats(): array` — счётчики `hits`, `misses`, `bypasses`, `stores`, `evictions`, `expired`, `entries`; `getEntryCount(): int` — текущее число записей.
- Middleware регистрируется первым, как внешний слой: `$server->use($cache)` до других middleware и handler'а. Сжатие выполняется позже в сериализаторе ответа, поэтому в кеше хранятся несжатые тела, а один и тот же кешированный ответ сжимается под `Accept-Encoding` конкретного клиента; заголовки `Content-Encoding`/`Vary` и сжатое тело формируются на выдаче (и не попадают в кеш).
- Хранилище заменяемо через `ResponseCacheStoreInterface`. Для общей между воркерами кеша переиспользуйте `RedisClient` (например, из DI) и передайте `new RedisResponseCacheStore($redisClient, 'app:http-cache:')`; тесты Redis-адаптера автоматически пропускаются (`Skipped`), если Redis недоступен.

Пример:

```php
<?php

declare(strict_types=1);

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Http\Cache\ResponseCacheMiddleware;
use Renesans\Http\Cache\ResponseCacheOptions;
use Renesans\Http\HttpServer;
use Renesans\Http\HttpServerOptions;
use Renesans\Http\Message\Response;

$server = new HttpServer(
    '127.0.0.1:8080',
    options: new HttpServerOptions(),
);

$cache = new ResponseCacheMiddleware(new ResponseCacheOptions(
    defaultTtl: 30,
    maxEntries: 500,
    maxBodyBytes: 512 * 1024,
));

$server->use($cache);

$server->setHandler(static function (ServerRequestInterface $request): ResponseInterface {
    return new Response(
        200,
        ['Content-Type' => 'application/json', 'Cache-Control' => 'public, max-age=30'],
        json_encode(['path' => $request->getUri()->getPath()], JSON_THROW_ON_ERROR),
    );
});

$cache->invalidate('/health');
$stats = $cache->getStats();
```

## TLS, ALPN и HTTP/2 на сервере

TLS завершается на транспортном слое `TcpServer` (пакет `renesans/server`): передайте `ServerOptions` с `TlsOptions` в конструктор `HttpServer`. Для перезагрузки сертификатов без рестарта используйте `HttpServer::reloadTlsCertificates()` (алиас `reload()`): обновляется SSL-контекст listen-сокета, новые handshake получают новый сертификат, существующие соединения не рвутся. `HttpKernel` дополнительно поддерживает `http.shutdown_timeout` (по умолчанию `5.0`) для мягкой остановки по `SIGTERM`/`SIGINT`. Неблокирующий handshake, таймаут, проверка файлов сертификата/ключа и метаданные соединения описаны в [`renesans/server`](../server/README.md).

```php
<?php

declare(strict_types=1);

use Renesans\Http\HttpServer;
use Renesans\Http\HttpServerOptions;
use Renesans\Http\Message\Response;
use Renesans\Server\ServerOptions;
use Renesans\Server\TlsOptions;

$server = new HttpServer(
    '127.0.0.1:8443',
    new ServerOptions(
        tls: new TlsOptions(
            localCert: __DIR__ . '/cert.pem',
            localKey: __DIR__ . '/key.pem',
            alpnProtocols: ['h2', 'http/1.1'],
        ),
    ),
    options: new HttpServerOptions(http2Enabled: true),
);

$server->setHandler(static fn (): Response => new Response(200, ['Content-Type' => 'text/plain'], 'Hello'));
```

Поведение ALPN:

- Если клиент и сервер согласовали `h2` (выбранный протокол доступен в `Connection::getTlsAlpnProtocol()`), `HttpServer` обслуживает соединение только как HTTP/2 over TLS: ждёт обязательный клиентский префейс `PRI * HTTP/2.0\r\n\r\nSM\r\n\r\n`. При неверном префейсе отправляется `GOAWAY(PROTOCOL_ERROR)` и соединение закрывается.
- Если согласован `http/1.1` или ALPN не использовался/не согласован, соединение обслуживается как HTTP/1.1. Cleartext h2c prior knowledge поверх TLS игнорируется: preface разбирается как HTTP/1.1 и даёт `505`.
- При `http2Enabled: false` соединение с ALPN `h2` закрывается без ответа.
- h2c prior knowledge и `Upgrade: h2c` работают только для plain TCP (`TlsOptions` не задан).

Поддерживаются два способа h2c:

1. **Prior knowledge** — plain TCP-соединение сразу начинается с префейса `PRI * HTTP/2.0\r\n\r\nSM\r\n\r\n` (`Renesans\Http2\ConnectionPreface::BYTES`). Сервер проверяет начало первого чтения; при совпадении переключается на HTTP/2, отправляет свои `SETTINGS` и обслуживает потоки. Если первые байты не совпадают с префейсом, это обычный HTTP/1.1.
2. **`Upgrade: h2c`** — HTTP/1.1-запрос с `Connection: Upgrade`, `Upgrade: h2c` и ровно одним заголовком `HTTP2-Settings` (base64url-encoded payload SETTINGS). Требуется версия `1.1`; иначе, при отсутствии/дублировании `HTTP2-Settings`, неверном base64url или некорректном payload сервер отвечает `400`. После проверки отправляется `101 Switching Protocols`, настройки клиента применяются, а исходный запрос обслуживается как поток `1`; затем сервер ждёт префейс и последующие фреймы.

Поведение и ограничения HTTP/2:

- Заголовки проходят строгую валидацию `Renesans\Http2\Server\RequestHeaderValidator`: псевдозаголовки `:method`, `:scheme`, `:authority`, `:path` (порядок, дубликаты, допустимые значения), `:path = *` только для `OPTIONS`, обязательные `:method`/`:scheme`/`:path`, authority из `:authority` или `Host`, конфликт `:authority`/`Host` и `Content-Length`; запрещены connection-specific заголовки (`connection`, `keep-alive`, `proxy-connection`, `transfer-encoding`, `upgrade`), `TE` допускается только со значением `trailers`, имена только в нижнем регистре. Ошибки дают `GOAWAY(PROTOCOL_ERROR)` или `RST_STREAM`.
- Поддерживаются `CONTINUATION` для больших блоков заголовков (в пределах `maxHeaderBytes`, не более 32 последовательных `CONTINUATION`-кадров), `SETTINGS`/`SETTINGS ACK`, `PING`/`PING ACK`, `WINDOW_UPDATE`, `RST_STREAM`, клиентский `GOAWAY`.
- Незавершённый кадр (таймаут кадра) и незавершённый блок заголовков с ожиданием `CONTINUATION` (таймаут заголовков) ограничены по времени: используется `keepAliveTimeout`, если он больше `0`, иначе внутренние значения по умолчанию (30 и 60 с); по таймауту отправляется `GOAWAY(ENHANCE_YOUR_CALM)`.
- `:scheme` привязывается к фактическому TLS-состоянию соединения: `https` только поверх TLS, `http` только без TLS; несоответствие — `RST_STREAM(PROTOCOL_ERROR)`.
- `PUSH_PROMISE` от клиента не принимается (`PROTOCOL_ERROR`), в своих `SETTINGS` сервер объявляет `ENABLE_PUSH=0`. Сервер может отправлять собственные push-промисы через `setPushHandler()`/`onPush()`, соблюдая `SETTINGS_ENABLE_PUSH` клиента — см. [PushRequest и Server Push](#pushrequest-и-server-push).
- Превышение `http2MaxConcurrentStreams` — отказ `REFUSED_STREAM`; превышение `maxBodyBytes`/`maxHeaderBytes` — отказ потока/соединения; нарушение framing/HPACK завершается `GOAWAY` с соответствующим `ErrorCode` (`FRAME_SIZE_ERROR`, `COMPRESSION_ERROR`, `PROTOCOL_ERROR`).
- В HTTP/2 middleware, router, error handler и `StreamingBody` работают так же, как в HTTP/1.1; `getProtocolVersion()` равен `2.0`, `SERVER_PROTOCOL` — `HTTP/2.0`.
- TLS-терминация выполняется `TcpServer` (OpenSSL); `HttpServer` выбирает протокол по ALPN-метаданным `Connection` и не поддерживает несколько сертификатов/SNI-выбор на одном сокете. HTTP/2 поверх TLS возможен только при согласованном ALPN `h2`.

## События жизненного цикла HTTP

`HttpServer` публикует события запроса через PSR-14 диспетчер (`Psr\EventDispatcher\EventDispatcherInterface`), переданный в конструктор (`eventDispatcher:`) или через `setEventDispatcher(?EventDispatcherInterface $dispatcher)`. Если диспетчер не задан — публикация no-op. `HttpKernel` из `renesans/application` подставляет зарегистрированный в контейнере диспетчер автоматически.

События в `Renesans\Http\Events` (наследуют `RequestEvent`, реализуют PSR `StoppableEventInterface`; доступны `getRequest()`, `getRequestId()`, `getRoute()`, `isPropagationStopped()`, `stopPropagation()`):

| Событие | Когда публикуется | Дополнительно |
|---------|-------------------|---------------|
| `RequestReceived` | Перед запуском pipeline обработки запроса | `getRequest()` — входящий запрос |
| `RequestFailed` | Если обработчик/middleware бросил исключение (после разрешения error handler'ом) | `getError(): Throwable`, `getResponse(): ?ResponseInterface` — итоговый ответ ошибки (если есть) |
| `RequestHandled` | После получения ответа (успешного или ошибки), перед отправкой и закрытием request scope | `getResponse(): ResponseInterface` |

Порядок для одного запроса: `RequestReceived` → (`RequestFailed`, если была ошибка) → `RequestHandled`. Публикация выполняется внутри `RequestScopeInterface::run()` и ровно один раз на запрос HTTP/1.1 (включая каждый запрос keep-alive), HTTP/2-поток и pushed-поток; для h2c вызов идёт через тот же `HttpServer::dispatch()`. Ошибки слушателей изолированы и не ломают обработку/отправку ответа. `getRoute()` возвращает атрибут `_route` (например, шаблон маршрута при ошибке из `Router`), иначе путь URI; `getRequestId()` — атрибут `request_id`, иначе заголовок `X-Request-Id`.

```php
use Renesans\Events\EventDispatcher;
use Renesans\Http\Events\RequestFailed;
use Renesans\Http\Events\RequestHandled;
use Renesans\Http\Events\RequestReceived;
use Renesans\Http\HttpServer;

$dispatcher = new EventDispatcher();
$dispatcher->listen(RequestReceived::class, static function (RequestReceived $event): void {
    // $event->getRequest(), $event->getRequestId()
});
$dispatcher->listen(RequestFailed::class, static function (RequestFailed $event): void {
    // $event->getError(), $event->getResponse(), $event->getRoute()
});
$dispatcher->listen(RequestHandled::class, static function (RequestHandled $event): void {
    // $event->getResponse()->getStatusCode(), $event->getRequestId()
});

$server = new HttpServer('127.0.0.1:8080');
$server->setEventDispatcher($dispatcher);
```

## Ошибки и request scope

- Обработка ошибок — слой PSR-15 pipeline: boundary вокруг каждого middleware/handler превращает исключение в `Response`, который затем проходит пост-обработку внешних middleware (security headers, cookies, request-id, tracing, метрики, access log). `setErrorHandler()` получает актуальный запрос с атрибутами middleware и `Router` (`_route`, `_route_params` и др.); поведение одинаково для HTTP/1.1 и HTTP/2. Формат по умолчанию для исключений описан в разделе [Problem Details и ошибки](#problem-details-и-ошибки).
- `RequestScopeInterface::run()` вызывается для каждого HTTP/1.1-запроса (включая keep-alive), каждого обычного/upgrade/pushed HTTP/2-потока и upgrade-обработчика; scope освобождается после ответа даже при исключении. `HttpServer::setRequestScope()`/конструктор принимают реализацию; `renesans/application` подключает `ContainerRequestScope` на базе `Container::withScope()`.

## Лимиты и таймауты

- Ошибки парсинга HTTP/1.1 отдаются с кодами: `400` (некорректный запрос/заголовки/тело), `414` (слишком длинная request line), `431` (превышены `maxHeaderBytes`/`maxHeaderCount`), `413` (тело больше `maxBodyBytes`), `501` (неизвестный `Transfer-Encoding`), `505` (неподдерживаемая версия), `500` — внутренние ошибки; после ответа с ошибкой соединение закрывается.
- При `Expect: 100-continue` промежуточный `100 Continue` отправляется только если тело укладывается в лимит; при превышении клиент получает `413` без чтения тела.
- `maxBodyBytes = 0` запрещает тела; `Content-Length` с неверным синтаксисом или конфликтующие значения отклоняются.
- Таймауты чтения/записи сокета задаются `ServerOptions` (`readTimeout`/`writeTimeout`) в `renesans/server`; `keepAliveTimeout` в `HttpServerOptions` управляет простоем между запросами HTTP/1.1, ожиданием первых байт preface/запроса, а также (если больше `0`) таймаутами незавершённого HTTP/2-кадра/блока заголовков. `stop($timeout)` ждёт завершения активных запросов до указанного времени.
- Сервер не потокобезопасен: один процесс, один event loop.

## Интеграция

- [`renesans/http-core`](../http-core/README.md) — прикладной слой без транспорта (`Router`, middleware, CORS, compression, static, SSE, versioning, cache, multipart, serialization, errors, events).
- [`renesans/http-server`](../http-server/README.md) — HTTP/1.1 и HTTP/2-транспорт (`HttpServer`, `HttpServerOptions`, `UpgradeContext`, `PushRequest`, server internals).
- [`renesans/server`](../server/README.md) — транспорт (`TcpServer`, `Connection`, `ServerOptions`, `TlsOptions`).
- [`renesans/http-message`](../http-message/README.md) — PSR-7 `Request`/`Response`/`ServerRequest`/`Stream`.
- `psr/event-dispatcher` — интерфейсы для HTTP lifecycle-событий; `renesans/events` — готовая реализация диспетчера.
- [`renesans/http2`](../http2/README.md) — кодек фреймов (включая `Frame::pushPromise()`), HPACK, `Settings`, валидация заголовков и `ConnectionPreface`.
- [`renesans/websocket`](../websocket/README.md) — `WebSocketServer::attach(HttpServer $http)` регистрирует `onUpgrade('websocket', ...)`.
- [`renesans/http-client`](../http-client/README.md) — клиент для HTTP/1.1, HTTPS (ALPN `h2`) и h2c (prior knowledge и `Upgrade: h2c`).
- [`renesans/coroutine`](../coroutine/README.md), [`renesans/event-loop`](../event-loop/README.md) — handler'ы, middleware и обработчики upgrade могут использовать `delay`, `async`, `await` и `Future`.

## Версионирование API и депрекации

Пространство имён: `Renesans\Http\Versioning`.

### ApiVersion

```php
use Renesans\Http\Versioning\ApiVersion;

$version = ApiVersion::parse('v1.2'); // 1.2.0; принимает 1, 1.2, 1.2.3, v1.2.3
(string) $version;                    // "1.2.0"
$version->toShortString();            // "1.2.3" или "1" для x.0.0
$version->compareTo(ApiVersion::parse('1.10.0')); // -1
$version->equals(new ApiVersion(1, 2, 0));        // true
ApiVersion::tryParse('bad');          // null
```

Некорректный формат в `parse()`/конструкторе приводит к `InvalidArgumentException`.

### ApiVersionResolver

`ApiVersionResolver` реализует `ApiVersionResolverInterface::resolve(ServerRequestInterface): ApiVersionResolution` и умеет определять версию из трёх источников с настраиваемым приоритетом:

1. заголовок `X-API-Version` (имя настраивается);
2. параметр media type в `Accept`: `application/json;version=1`, `application/json; version="2.1"`;
3. path-префикс: по умолчанию `/api/v{version}` и `/v{version}` (можно `{major}` и собственные шаблоны).

```php
use Renesans\Http\Versioning\ApiVersionResolver;
use Renesans\Http\Versioning\ApiVersionSource;

$resolver = new ApiVersionResolver(
    priority: [ApiVersionSource::Accept, ApiVersionSource::Header, ApiVersionSource::Path],
    headerName: 'X-API-Version',
    acceptParameter: 'version',
    pathPatterns: ['/api/v{version}', '/v{version}'],
);

$resolution = $resolver->resolve($request);
// $resolution->version (ApiVersion|null), ->source (ApiVersionSource|null),
// ->raw, ->error (строка при невалидном формате), ->isValid(), ->hasVersion()
```

Первый источник с непустым значением выигрывает; невалидный формат в найденном источнике возвращает ошибку (`error !== null`), fallback на следующие источники не выполняется.

### ApiVersionMiddleware

```php
use Renesans\Http\Versioning\ApiVersionMiddleware;
use Renesans\Http\Versioning\ApiVersionMiddlewareOptions;

$middleware = new ApiVersionMiddleware(
    new ApiVersionMiddlewareOptions(
        supported: ['1', '2.0.0'],
        deprecated: [
            '1.0.0' => [
                'sunset' => '2027-12-31', // нормализуется в HTTP-date (RFC 8594)
                'link' => 'https://api.example.com/deprecations/v1',
                'since' => '2026-01-01',
                'warning' => 'Use v2 instead', // опционально
            ],
            '1.1.0' => '2027-06-30', // строка = дата Sunset
        ],
        defaultVersion: '2', // используется, если версия не указана; null — прозрачный пропуск
        attributeName: 'api_version',
        responseHeaderName: 'X-API-Version',
        unsupportedStatus: 406, // можно 400
        invalidFormatStatus: 400,
        enabled: true,
        addHeaderToResponses: true,
    ),
    // резолвер опционален: ApiVersionResolverInterface или callable(ServerRequestInterface): ApiVersion|string|null
    resolver: static fn ($request) => $request->getHeaderLine('X-Custom-Version') ?: null,
);

$server->use($middleware);
// опции также можно передать массивом: new ApiVersionMiddleware(['supported' => ['1', '2'], 'default_version' => '2'])
```

Поведение:

- в запрос добавляются атрибуты: `api_version` (`ApiVersion`), `api_version_string` (`"1.2.0"`), `api_version_source` (`header|accept|path|default|resolver`);
- в ответ добавляется `X-API-Version: <major.minor.patch>` (если `addHeaderToResponses=true`);
- невалидный формат версии → `400` `application/problem+json` (`invalidFormatStatus`);
- неподдерживаемая версия → `406` `application/problem+json` (`unsupportedStatus`) с перечнем supported-версий в `detail`;
- депрекированная версия (из `deprecated`) считается поддерживаемой даже вне `supported` и получает заголовки `Deprecation: true`, `Sunset`, `Link: <url>; rel="deprecation"`, `Warning: 299 - "API version ... is deprecated"`; `warning` из конфига отображается в кавычках Warning;
- если версия не указана и `defaultVersion=null`, запрос проходит без изменений (атрибуты/заголовок не добавляются);
- при `enabled=false` middleware полностью прозрачен (даже невалидный заголовок игнорируется).

### DeprecationMiddleware и DeprecationHeaders

Для отдельных маршрутов/ответов (по пути/методам/предикату, например по имени маршрута в атрибуте запроса):

```php
use Renesans\Http\Versioning\ApiDeprecation;
use Renesans\Http\Versioning\DeprecationHeaders;
use Renesans\Http\Versioning\DeprecationMiddleware;

$middleware = new DeprecationMiddleware(
    new ApiDeprecation(
        sunset: '2027-12-31',
        link: 'https://api.example.com/deprecations/legacy',
        warning: null,
        since: '2026-01-01',
    ),
    paths: ['/legacy/*', '/old-endpoint'], // '*' — wildcard
    methods: ['GET', 'POST'],
    predicate: static function ($request): bool {
        return $request->getAttribute('route_name') !== 'internal';
    },
    subject: 'Legacy endpoint',
);

// Точечно в контроллере/обработчике:
$response = DeprecationHeaders::apply($response, [
    'sunset' => '2027-12-31',
    'link' => 'https://api.example.com/deprecations/legacy',
]);
$response = DeprecationHeaders::forVersion($response, '1.0.0', $deprecation);
$headers = (new ApiDeprecation(sunset: '2027-12-31'))->headers('GET /users');
```

Заголовки: `Deprecation: true`, `Sunset` (HTTP-date), `Link: <...>; rel="deprecation"` (если задан `link`), `Warning: 299 - "..."` (текст из `warning` или `<subject> is deprecated`).

## Тесты

```bash
docker compose exec -T php ./vendor/bin/phpunit packages/http/tests
```

## Dev-страницы ошибок и maintenance mode

- `Renesans\Http\Dev\ErrorRendererInterface`; `ErrorRenderer` выбирает HTML/JSON по `Accept`
  и режиму debug: `HtmlErrorRenderer` (dev, экранированный stack trace, snippet, request
  metadata с маскированием секретов), `JsonErrorRenderer` (`application/problem+json`).
  `HttpServer::setErrorRenderer(?ErrorRendererInterface)`; `HttpKernel` настраивает рендерер
  через `http.error_renderer`/`http.error_debug`/`app.debug`. В production generic `500` не
  раскрывает сообщение/стектрейс.
- `Renesans\Http\Maintenance\MaintenanceMode` (флаг-файл/резолвер, `enable()/disable()`),
  `MaintenanceOptions` (`retryAfter`, `allowIps`, `trustedProxies`, `secret`, `secretHeader`,
  `secretQuery`, `secretCookie`, `exceptPaths` по умолчанию `['/health', '/health/*']`, `title`,
  `message`), `MaintenanceMiddleware`: `503` + `Retry-After` + `Cache-Control: no-store`, JSON
  Problem Details или HTML, bypass по IP/CIDR/секрету/health-путям; upgrade-handshake тоже
  проходит через middleware.
