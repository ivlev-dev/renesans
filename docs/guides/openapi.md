# OpenAPI 3.1 и документация API

Пакет: [`renesans/openapi`](https://github.com/ivlev-dev/renesans/blob/main/packages/openapi/README.md). Пространство имён `Renesans\OpenApi`.
Генерация OpenAPI 3.1 из маршрутов `Renesans\Http\Router`, DTO, атрибутов `renesans/serializer` и
`renesans/validation`, а также отдача JSON и Swagger UI.

## Быстрый старт

```php
<?php

declare(strict_types=1);

use Renesans\Http\Router;
use Renesans\OpenApi\Attribute\ApiOperation;
use Renesans\OpenApi\Attribute\ApiParam;
use Renesans\OpenApi\Attribute\ApiResponse;
use Renesans\OpenApi\OpenApiGenerator;
use Renesans\OpenApi\OpenApiHandler;
use Renesans\OpenApi\SecurityScheme;
use Renesans\OpenApi\SwaggerUiHandler;
use Renesans\Serializer\Attribute\SerializedName;
use Renesans\Validation\Attribute\Email;
use Renesans\Validation\Attribute\Required;

final class UserResponse
{
    public function __construct(
        public int $id,
        #[SerializedName('full_name')]
        public string $name,
        #[Email]
        public string $email,
    ) {}
}

final class CreateUserRequest
{
    #[Required]
    public string $name;

    #[Required]
    #[Email]
    public string $email;
}

final class UserController
{
    #[ApiOperation(operationId: 'getUser', summary: 'Получить пользователя', tags: ['users'])]
    #[ApiResponse(status: 200, description: 'Пользователь', type: UserResponse::class)]
    public function show(#[ApiParam(name: 'id', in: 'path', type: 'integer', required: true)] int $id): UserResponse
    {
        return new UserResponse($id, 'Иван', 'ivan@example.com');
    }

    #[ApiOperation(operationId: 'createUser', summary: 'Создать пользователя')]
    public function create(CreateUserRequest $request): UserResponse
    {
        return new UserResponse(1, $request->name, $request->email);
    }
}

$router = new Router();
$controller = new UserController();
$router->get('/users/{id:\d+}', [$controller, 'show']);
$router->post('/users', [$controller, 'create']);

$generator = OpenApiGenerator::fromRouter($router)
    ->info('Users API', '1.0.0', 'Пример API')
    ->server('https://api.example.com')
    ->tag('users', 'Пользователи')
    ->securityScheme('bearerAuth', SecurityScheme::bearer('JWT'));

$router->get('/openapi.json', new OpenApiHandler($generator));
$router->get('/docs', new SwaggerUiHandler('/openapi.json', 'API Documentation'));
```

`OpenApiGenerator::fromRouter()` читает приватное свойство `routes` у `Router` через рефлексию.
Поддерживаются статические/динамические маршруты, параметры `{name}` и `{name:regex}` (паттерн
`\d+`/`[0-9]+` даёт `type: integer`), несколько методов на пути, `[object, method]`,
`[class, method]`, `__invoke`, `RequestHandlerInterface`, callable-строка, функции и замыкания.
DTO-параметр становится `application/json` `requestBody`, DTO-возврат — `200`/`201` со схемой
`$ref`, `void`/отсутствие типа — `204`. `ApiOperation(security: [])` отключает безопасность
операции.

## Атрибуты

| Атрибут | Цель | Назначение |
|---|---|---|
| `ApiSchema(name, title, description, ...)` | класс | метаданные компонента-схемы |
| `ApiProperty(...)` | свойство/параметр | переопределение имени/типа/примера/required |
| `ApiHide` | класс/метод/свойство/параметр | исключить из схемы/документа |
| `ApiOperation(operationId, summary, description, tags, deprecated, security)` | метод | операция |
| `ApiTag(name, description)` | класс/метод | теги |
| `ApiParam(name, in, description, required, ...)` | класс/метод/параметр/свойство | параметры path/query/header/cookie |
| `ApiRequestBody(...)` | класс/метод/параметр | тело запроса |
| `ApiResponse(status, description, type, ...)` | класс/метод | ответы (повторяемый) |
| `ApiResponses(responses)` | класс/метод | список ответов |
| `ApiSecurity(name, scopes)` | класс/метод | требования безопасности |
| `ApiExample(...)` | класс/свойство/параметр | примеры |

Схемы строит `SchemaGenerator(?ReflectionCache $reflection = null, bool $strict = false)`:
поддерживаются скаляры, `array<T>`/`T[]`/`list<T>`, `array<string, T>` (`additionalProperties`),
`DateTimeInterface`, backed enum, `?T` (`nullable: true`), union (`oneOf`), intersection (`allOf`),
PHPDoc `@var`/`@param` generics. Атрибуты `SerializedName`, `Ignore`, `DateTimeFormat`,
`Required`, `NotBlank`, `Length`, `Range`, `Email`, `Url`, `Regex`, `Choice`, `Integer`, `Numeric`,
`Positive`, `Boolean`, `DateTime`, `Uuid`, `Count`, `Each`, `Valid` переносятся в JSON Schema
(`required`, `minLength`, `maximum`, `format`, `enum`, `pattern`, `minItems`, ...).

Для ручной сборки используйте `OpenApiBuilder` (`info()`, `server()`, `tag()`, `securityScheme()`,
`defaultSecurity()`, `schema()`, `path()`, `build()`, `toArray()`, `toJson()`) или `OpenApiRoute`.
`Document::toJson()` детерминирован (ключи в стабильном порядке).

## Валидация документа и отдача

```php
use Renesans\OpenApi\OpenApiValidator;

$result = (new OpenApiValidator())->validate($generator->generate());
foreach ($result->errors() as $error) { /* ... */ }
foreach ($result->warnings() as $warning) { /* ... */ }
```

`OpenApiValidator` проверяет `openapi: 3.1.0`, `info`, `paths`, HTTP-методы, уникальность
`operationId`, `responses`, параметры и `{param}` в пути, компонентные схемы и внутренние `$ref`,
типы `securitySchemes`; предупреждает об отсутствии `operationId` и внешних `$ref`.

`OpenApiHandler` принимает `Document`, `OpenApi` или `OpenApiGenerator`, отвечает `200` с
`Content-Type: application/json; charset=utf-8`, поддерживает `GET`/`HEAD`, на остальные методы —
`405` с `Allow: GET, HEAD`. `SwaggerUiHandler` отдаёт HTML с CDN Swagger UI, зафиксированным на
`swagger-ui-dist@5.36.0` с SRI (`integrity` + `crossorigin="anonymous"`) и экранирует заголовок
и URL спецификации.

## Ограничения

- Извлечение маршрутов из `Router` опирается на рефлексию приватного свойства `routes`; при
  изменении внутреннего устройства роутера потребуется обновить `RouteRegistry`.
- `nullable` записывается как `nullable: true` (совместимо с инструментами, но в OpenAPI 3.1 также
  допустим `type: [T, null]`/`oneOf`).
- Unit-enum не поддерживаются — используйте backed enum.
- Разбираются простые PHPDoc-generics; сложные шаблоны/условные типы PHPStan не поддерживаются.
- `Xml*`, `CollectionOf` и `Groups` не отображаются в OpenAPI.
- `OpenApiHandler`/`SwaggerUiHandler` не проверяют путь — монтируйте их на нужный URL в роутере.
- Swagger UI загружается с CDN; для офлайн-окружений отдайте собственную статику.

## Тесты

```bash
docker compose exec -T php ./vendor/bin/phpunit packages/openapi/tests
docker compose exec -T php ./vendor/bin/phpstan analyse --memory-limit=1G packages/openapi
```

## Runtime-валидация запросов и ответов

- `OpenApiRequestValidator` принимает `Document`/`OpenApi`/`OpenApiGenerator`/массив/JSON-строку/
  путь к JSON-файлу (`fromArray()`, `fromJsonFile()`, `fromGenerator()`, `fromRouter()`),
  кеширует распарсенный документ (`compiledCacheDirectory`: JSON-файл `openapi-<sha1>.json`,
  каталог `0700`, файл `0600`, без исполнения PHP-кода; переиспользуется, пока исходник не изменился). Сопоставляет path+method по
  `{param}`-шаблонам (статические пути приоритетнее, `HEAD` → `GET`), разрешает `$ref`
  (`#/components/...`), проверяет path/query/header/cookie-параметры (required, type/coercion,
  format, enum, min/max/length/pattern, массивы `form`/`simple`/`spaceDelimited`/`pipeDelimited`)
  и JSON-тело (`requestBody.required`, media type, вложенные объекты/массивы,
  `additionalProperties`, `oneOf/anyOf/allOf/not`, `nullable`, `type: [T, null]`, `enum`/`const`,
  форматы). Ошибки — `ValidationError` (`location`, `pointer` JSON Pointer, `field`, `message`),
  `errorsByField()` для Problem Details. Тело запроса не теряется (seekable поток
  восстанавливается, не-seekable пересоздаётся).
- `validateResponse()` проверяет статус (код/`NXX`/`default`) и JSON-схему ответа; не-JSON,
  бинарные и non-seekable streaming-ответы пропускаются без чтения.
- `OpenApiValidationMiddleware` (PSR-15) + `OpenApiValidationOptions`: `mode` `enforce`/`log`,
  `validateResponse`, `ignorePaths` (glob `*`), `ignoreMethods`, `statusCode`, `failureHandler`,
  `compiledCacheDirectory`, `allowUndocumentedRoutes` (по умолчанию `false` — маршрут/метод без
  операции в спецификации в `enforce` отклоняется `400`/`422` Problem Details; `true` отключает
  проверку недокументированных маршрутов). В enforce-режиме ошибка запроса → `400`/`422`
  `application/problem+json` (существующий `ProblemDetails`), невалидный ответ → обобщённый `500`
  Problem Details без внутренних подробностей (детали ошибок пишутся в логгер); в `log` — пишет
  предупреждение и пропускает. **BC:** старые приложения в `enforce` теперь получают ошибки на
  маршрутах, отсутствующих в OpenAPI; добавьте операции в документ или явно
  `allowUndocumentedRoutes: true`.
- Ограничения: `deepObject` query-объекты и non-JSON тела (multipart/form-urlencoded) не
  валидируются; `OpenApiGenerator`/`RouteRegistry` по-прежнему читают приватный `Router::$routes`
  через рефлексию (публичного `Router::routes()` нет).

## Версионирование API

См. раздел версионирования в [`http-api.md`](http-api.md) (namespace `Renesans\Http\Versioning`).
`ApiVersionResolver` + `ApiVersionMiddleware` поддерживают `X-API-Version`, media type
`version=`, path-префиксы; `DeprecationMiddleware`/`DeprecationHeaders` добавляют `Deprecation`,
`Sunset`, `Link`, `Warning`. В OpenAPI документ можно добавить `servers`/описания версий через
`OpenApiGenerator`, runtime-проверку версии выполняет `ApiVersionMiddleware`.

```php
use Renesans\Http\Versioning\ApiVersionMiddleware;
use Renesans\Http\Versioning\ApiVersionMiddlewareOptions;

$server->use(new ApiVersionMiddleware(new ApiVersionMiddlewareOptions(
    supported: ['1', '2'],
    deprecated: ['1' => '2027-01-01'],
    default: '2',
)));
```
