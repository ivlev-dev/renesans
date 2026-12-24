# HTTP API-слой: роутинг, контроллеры, CORS, multipart, ошибки и версии

Этот гайд описывает прикладной слой `renesans/http-core` (устанавливается метапакетом
`renesans/http` вместе с `renesans/http-server`; общий namespace `Renesans\Http\`): группы и
именованные маршруты, контроллеры и резолв аргументов, CORS, `multipart/form-data`, content
negotiation, Problem Details, версионирование, а также интеграцию с OpenAPI и
upgrade-запросами. Базовый сервер (`HttpServer` из `renesans/http-server`), статика, сжатие и
кэш описаны в [`http-server.md`](http-server.md); HTTP-тесты лежат в `packages/http/tests`.

## Роутер: группы, имена и per-route middleware

```php
<?php

declare(strict_types=1);

use Renesans\Http\Router;

$router = new Router();

$router->group('/api', function (Router $api): void {
    $api->group('/v1', function (Router $v1): void {
        $v1->get('/users/{id:\d+}', [UserController::class, 'show'])
            ->name('users.show')
            ->middleware($authMiddleware);
    }, ['namePrefix' => 'v1.', 'middleware' => [$requestIdMiddleware]]);
}, ['namePrefix' => 'api.', 'middleware' => [$corsMiddleware]]);

$url = $router->route('api.v1.users.show', ['id' => 42, 'page' => 2]);
// /api/v1/users/42?page=2

$router->routeExists('api.v1.users.show'); // true
```

- `group(string $prefix, callable(Router): mixed $routes, array|MiddlewareInterface|callable $middleware = [], string $namePrefix = '')`
  поддерживает вложенность; третий аргумент может быть middleware или массивом опций
  `['middleware' => ..., 'namePrefix' => ...]` (`name`/`as` — синонимы).
- `get/post/put/patch/delete/options/head/any`, `addRoute(method, path, handler, middleware = [])`.
  `ANY`/`*` соответствует любому методу. Порядок middleware:
  **глобальные `HttpServer::use()` → middleware групп (снаружи внутрь) → per-route middleware → handler**.
- `name(string $name)` именует последний зарегистрированный маршрут; дубликаты запрещены.
  `route(name, parameters = [], query = [])` генерирует URL (`rawurlencode` параметров, остаток —
  query string по RFC 3986); неизвестное имя — `RouteNotFoundException`, пропущенный параметр —
  `InvalidArgumentException`.
- Параметры пути `{name}` и `{name:regex}` (например `/users/{id:\d+}`) декодируются и доступны
  как атрибуты запроса, а также `_route_params`/`_route`. Путь перед матчингом нормализуется:
  `%2F` трактуется как `/`, сегменты `.`/`..` схлопываются и не попадают в параметры; кэш
  method-индексов ограничен allowlist-методами и явно зарегистрированными маршрутами. `HEAD`
  использует явный маршрут или fallback на `GET`; при совпадении пути и несовпадении метода —
  `405` + `Allow`.
- `throwHttpExceptions(true)` превращает `404`/`405` в `NotFoundException`/`MethodNotAllowedException`,
  которые error pipeline отдаёт как Problem Details. `setNotFoundHandler()`/
  `setMethodNotAllowedHandler()` позволяют вернуть свой `ResponseInterface`/массив.

## Контроллеры и аргументы

`ControllerResolver` и `ArgumentResolver` (`Renesans\Http\Routing`) поддерживают:

- `[ClassName::class, 'method']`, `[object, 'method']`, `'Class@method'`, callable,
  PSR-15 `RequestHandlerInterface`;
- параметры маршрута и query с приведением к `int`/`float`/`bool`/`string`
  (невалидное значение → `ArgumentResolutionException`, `400`);
- `ServerRequestInterface`/`ServerRequest`, `UriInterface`;
- сервисы из DI через `ServiceResolverInterface` (`ContainerServiceResolver` подключается
  `HttpKernel` автоматически);
- DTO из тела запроса и валидацию через `RequestMapper` и `Validator`
  (`$router->setBodyMapper(new RequestMapper()); $router->setValidator(new Validator());`):
  ошибка разбора тела → `415`/`400`, `ValidationException` (включая `#[Valid]`-вложенность) →
  `422` Problem Details с полем `errors`.

```php
final class UserController
{
    public function show(int $id): array
    {
        return ['id' => $id];
    }

    public function store(CreateUserDto $dto): array
    {
        // DTO уже провалидирован; исключение даст 422 Problem Details
        return ['created' => true];
    }
}
```

`setControllerResolver()`, `setArgumentResolver()`, `setContentNegotiator()` доступны для
точечной настройки; контракты `BodyMapperInterface`/`PayloadValidatorInterface` можно
реализовать явно.

## Content negotiation и авто-сериализация

`ContentNegotiator` (`Renesans\Http\Serialization`) сериализует результаты handler'а:

- `ResponseInterface` возвращается как есть;
- массив, DTO, `JsonSerializable`, `Traversable`, enum, `DateTimeInterface`, скаляр или `null`
  сериализуются по `Accept`;
- JSON (`application/json`, `application/*+json`) работает без зависимостей; XML подключается
  `CallbackFormatter` + `XmlEncoder` из `renesans/serializer`;
- учитываются q-веса, `*/*`, `application/*`; если формат не поддерживается — `406`
  `NotAcceptableException`.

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
$router = new \Renesans\Http\Router(contentNegotiator: $negotiator);
```

## CORS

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

- `allowedOrigins` поддерживает `*`, точные origin и glob (`https://*.example.com`); комбинация
  `allowedOrigins: ['*']` с `allowCredentials: true` запрещена — конструктор `CorsOptions`
  бросает `InvalidArgumentException` (fail-fast, нужен явный список origins). При
  `allowCredentials: true` всегда возвращается конкретный origin (не `*`).
- Preflight (`OPTIONS` + `Origin` + `Access-Control-Request-Method`) обрабатывается без handler:
  `204` с grant-заголовками и `Vary: Origin, Access-Control-Request-Method, Access-Control-Request-Headers`;
  запрещённый origin/method/header получает `204` без grant-заголовков.
- Обычные запросы с `Origin` получают `Access-Control-Allow-Origin/Credentials/Expose-Headers`,
  `Vary` дополняется `Origin`; запросы без `Origin` не меняются.
- Опции можно передать массивом (`allowed_origins`, `allowed_methods`, `allowed_headers`,
  `exposed_headers`, `allow_credentials`, `max_age`, `preflight_enabled`).

## Multipart/form-data и загрузка файлов

`MultipartParser` (`Renesans\Http\Multipart`) работает в HTTP/1.1 (`Content-Length` и `chunked`)
и HTTP/2, заполняя `getParsedBody()` и `getUploadedFiles()`:

- поля и файлы, вложенные имена `field[]`, `field[key]`, `field[key][]`, несколько файлов;
- бинарные данные, `filename`, `Content-Type`, `filename*` (RFC 5987);
- `filename` очищается от путей (`..\..\evil.bin` → `evil.bin`), управляющие символы отклоняются;
- лимиты `maxParts` (1000), `maxPartHeaderBytes` (16384), `maxFileBytes`, `maxFieldBytes`;
  превышение → `MultipartLimitExceededException` (`413`), битый payload →
  `MalformedMultipartException` (`400`); общий `HttpServerOptions::maxBodyBytes` продолжает
  действовать.
- Исходное тело остаётся доступным как поток. Multipart буферизуется в память в пределах
  `maxBodyBytes` (потокового multipart-парсера нет).

```php
use Renesans\Http\Multipart\MultipartParser;

$result = (new MultipartParser(maxParts: 100, maxFileBytes: 5 * 1024 * 1024))
    ->parse($contentType, $rawBody);
$fields = $result->getFields();
$files = $result->getFiles();
```

## Problem Details и ошибки

`ProblemDetails` и `ExceptionMapper` (`Renesans\Http\Error`) формируют `application/problem+json`
(RFC 9457): `type`, `title`, `status`, `detail`; для валидации — `errors: {field: [messages]}`.

Маппинг исключений:

| Исключение | Статус |
|---|---|
| `ValidationException` | `422` (+ `errors`) |
| `AuthenticationException` | `401` |
| `AuthorizationException`/`ForbiddenException` | `403` |
| `NotFoundException`/`RouteNotFoundException` | `404` |
| `MethodNotAllowedException` | `405` + `Allow` |
| `HttpException` (или `getStatusCode()`) | свой статус/заголовки |
| `UnsupportedMediaTypeException` | `415` |
| `MalformedPayloadException`/`MappingException` | `400` |
| прочие | `500` |

- `ErrorHandlingHandler` находится **внутри** PSR-15 pipeline: 500-ответы проходят через внешние
  middleware (security headers, cookies, request-id, tracing).
- `setProblemDetails(true)` включает Problem Details для generic `500`; без флага
  низкоуровневый `HttpServer` сохраняет обратную совместимость (`text/plain`, если клиент не
  запросил JSON). Через `HttpKernel` Problem Details включены по умолчанию.
- `setErrorDebug(true)` / `http.error_debug` / `app.debug` добавляет `trace` и `exception` в
  debug-ответе; в production generic `500` не содержит сообщения и стектрейса. HTML-страница
  ошибки в dev описана в [`dev-tools.md`](dev-tools.md).

## Версионирование и депрекации

Пространство имён `Renesans\Http\Versioning`:

- `ApiVersion` — `parse()`, `tryParse()`, сравнение, `toShortString()`, `JsonSerializable`.
- `ApiVersionResolver` определяет версию из `X-API-Version`, параметра `version=` в `Accept`
  (`application/json;version=1`) и path-префиксов (`/api/v1`, `/v1`; шаблоны настраиваются),
  приоритет источников задаётся.
- `ApiVersionMiddleware`/`ApiVersionMiddlewareOptions`: `supported`, `deprecated`, `default`,
  кастомный резолвер, режим `enabled`; кладёт атрибуты `api_version`, `api_version_string`,
  `api_version_source`, добавляет `X-API-Version`, для неподдерживаемой версии отдаёт `406`
  Problem Details, для deprecated — `Deprecation`, `Sunset`, `Link`, `Warning`.
- `DeprecationMiddleware`/`DeprecationHeaders`/`ApiDeprecation` — заголовки депрекации для
  отдельных путей/предикатов.

```php
use Renesans\Http\Versioning\ApiVersionMiddleware;
use Renesans\Http\Versioning\ApiVersionMiddlewareOptions;

$server->use(new ApiVersionMiddleware(new ApiVersionMiddlewareOptions(
    supported: ['1', '2'],
    deprecated: ['1' => '2027-01-01'],
    default: '2',
)));
```

## OpenAPI 3.1: генерация и runtime-валидация

- `OpenApiGenerator::fromRouter($router)` (либо ручные маршруты/`OpenApiRoute`) собирает
  документ OpenAPI 3.1 из маршрутов, DTO, атрибутов `ApiOperation`, `ApiParam`, `ApiResponse`,
  `ApiSchema`, `ApiSecurity`, `ApiTag`; `OpenApiValidator` проверяет сам документ,
  `SwaggerUiHandler` отдаёт UI.
- `OpenApiRequestValidator` валидирует входящие запросы по документу/JSON-файлу/генератору:
  path/query/header/cookie-параметры (required, type/coercion, format, enum, min/max/length,
  pattern, массивы), JSON body (`requestBody.required`, вложенные объекты/массивы,
  `additionalProperties`, `$ref`, `allOf/oneOf/anyOf/not`, `nullable`, `enum`/`const`).
  Тело запроса не теряется (seekable-поток восстанавливается, не-seekable пересоздаётся).
- `validateResponse()` проверяет статус и JSON-схему ответа; не-JSON/бинарные/streaming-ответы
  пропускаются без чтения.
- `OpenApiValidationMiddleware` + `OpenApiValidationOptions`: режим `enforce`/`log`, `ignorePaths`,
  `ignoreMethods`, `validateResponse`, кастомный `failureHandler`; ошибки запроса — `400`/`422`
  Problem Details, невалидный ответ в enforce-режиме → обобщённый `500` Problem Details без
  внутренних подробностей (детали пишутся в логгер). Полный пример — в
  [`openapi.md`](openapi.md).

## Upgrade-запросы (WebSocket) через middleware

Upgrade-handshake проходит через общий PSR-15 pipeline глобальных middleware (`HttpServer::use()`):
`SessionMiddleware`, `AuthMiddleware`, `RateLimitMiddleware`, security headers, request-id,
tracing. Middleware может отклонить handshake ответом `401`/`403`/`429` — тогда `101` не
отправляется и соединение закрывается. Per-route middleware роутера к handshake не применяются.

- Новый контракт: `UpgradeHandlerInterface::handleUpgrade(ServerRequestInterface, UpgradeContext): ResponseInterface`.
  `101` означает принятие upgrade; продолжение регистрируется `UpgradeContext::afterUpgrade(callable(Connection): void)`
  и выполняется в том же request scope после отправки `101`.
- Legacy `onUpgrade(string $protocol, callable(UpgradeContext): void)` сохранён: middleware
  выполняются до вызова, `accept(ResponseInterface)` отправляет ответ, пост-обработка заголовков
  middleware применяется, но `accept()` синхронен (для WebSocket `WebSocketServer` уже использует
  `UpgradeHandlerInterface`).
- `RequestReceived/RequestHandled/RequestFailed` для upgrade не публикуются (исключения при этом
  доходят до error handler).

```php
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Http\Message\Response;
use Renesans\Http\UpgradeContext;
use Renesans\Http\UpgradeHandlerInterface;

$server->onUpgrade('custom', new class () implements UpgradeHandlerInterface {
    public function handleUpgrade(ServerRequestInterface $request, UpgradeContext $context): ResponseInterface
    {
        $context->afterUpgrade(static function (\Renesans\Server\Connection $connection) use ($request): void {
            // протокол владеет соединением; выполняется в request scope
        });

        return new Response(101, ['Upgrade' => 'custom', 'Connection' => 'Upgrade']);
    }
});
```

## См. также

- [`http-server.md`](http-server.md) — сервер, статика, сжатие, кэш, stream/push, TLS/ALPN.
- [`dev-tools.md`](dev-tools.md) — dev/prod error renderer, профайлер/debug toolbar, maintenance.
- [`openapi.md`](openapi.md) — генерация, Swagger UI и runtime-валидация.
- [`../architecture/http-lifecycle.md`](../architecture/http-lifecycle.md) — жизненный цикл запроса.
