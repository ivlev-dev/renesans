# Renesans OpenAPI

> Пакет входит в монорепозиторий Renesans и не публикуется отдельно в Packagist: подключение — через path-репозиторий `packages/*` корневого `composer.json` (см. [README](../../README.md)) или git-тег монорепозитория `v0.1.0`.

Генерация OpenAPI 3.1 документов из PHP-типов, DTO, атрибутов сериализации/валидации и маршрутов `Renesans\Http\Router`.

## Установка

Пакет подключается как `renesans/openapi` (PHP 8.6, `strict_types=1`). Зависимости: `renesans/http`, `renesans/http-message`, `renesans/reflection`, `renesans/serializer`, `renesans/validation`, `psr/http-message`.

## Быстрый старт

### DTO

```php
use Renesans\OpenApi\Attribute\ApiProperty;
use Renesans\OpenApi\Attribute\ApiSchema;
use Renesans\Serializer\Attribute\SerializedName;
use Renesans\Validation\Attribute\Email;
use Renesans\Validation\Attribute\Required;

#[ApiSchema(description: 'Пользователь')]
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
    #[ApiProperty(description: 'Имя пользователя', example: 'Иван')]
    public string $name;

    #[Required]
    #[Email]
    public string $email;
}
```

### Контроллер

```php
use Renesans\OpenApi\Attribute\ApiOperation;
use Renesans\OpenApi\Attribute\ApiParam;
use Renesans\OpenApi\Attribute\ApiResponse;
use Renesans\OpenApi\Attribute\ApiSecurity;
use Renesans\OpenApi\Attribute\ApiTag;

#[ApiTag('users')]
#[ApiSecurity('bearerAuth')]
final class UserController
{
    #[ApiOperation(operationId: 'getUser', summary: 'Получить пользователя', tags: ['users'])]
    #[ApiResponse(status: 200, description: 'Пользователь', type: UserResponse::class)]
    #[ApiResponse(status: 404, description: 'Не найден')]
    #[ApiSecurity('bearerAuth', ['read'])]
    public function show(#[ApiParam(name: 'id', in: 'path', type: 'integer', required: true)] int $id): UserResponse
    {
        return new UserResponse($id, 'Иван', 'ivan@example.com');
    }

    #[ApiOperation(operationId: 'createUser', summary: 'Создать пользователя')]
    public function create(CreateUserRequest $request): UserResponse
    {
        return new UserResponse(1, $request->name, $request->email);
    }

    #[ApiOperation(operationId: 'deleteUser')]
    public function delete(int $id): void
    {
    }
}
```

### Router и генерация JSON

```php
use Renesans\Http\Router;
use Renesans\OpenApi\OpenApiGenerator;
use Renesans\OpenApi\SecurityScheme;

$router = new Router();
$controller = new UserController();
$router->get('/users/{id:\d+}', [$controller, 'show']);
$router->post('/users', [$controller, 'create']);
$router->delete('/users/{id:\d+}', [$controller, 'delete']);

$generator = OpenApiGenerator::fromRouter($router)
    ->info('Users API', '1.0.0', 'Пример API')
    ->server('https://api.example.com')
    ->tag('users', 'Пользователи')
    ->securityScheme('bearerAuth', SecurityScheme::bearer('JWT'));

$document = $generator->generate();
$array = $document->toArray();
$json = $document->toJson();
```

`fromRouter()` читает приватное свойство `routes` у `Renesans\Http\Router` через рефлексию и не меняет публичный API роутера. Пути с паттернами (`/users/{id:\d+}`) нормализуются в `/users/{id}`, паттерн `\d+`/`[0-9]+` выводит `type: integer` для path-параметра. Поддерживаются статические маршруты, динамические параметры, несколько методов на одном пути, контроллеры `[object, method]`, `[class, method]`, `__invoke`-объекты, `RequestHandlerInterface`, callable-строка, функции и замыкания.

Метку операции можно передать через резолвер метаданных:

```php
$generator = OpenApiGenerator::fromRouter(
    $router,
    static fn (\Renesans\OpenApi\OpenApiRoute $route): array => $route->path === '/health'
        ? ['summary' => 'Проверка доступности', 'tags' => ['system']]
        : [],
);
```

Ручная регистрация маршрутов без рефлексии:

```php
use Renesans\OpenApi\OpenApiGenerator;
use Renesans\OpenApi\OpenApiRoute;

$generator = new OpenApiGenerator();
$generator->route('GET', '/ping', null, [
    'operationId' => 'ping',
    'summary' => 'Ping',
    'responses' => ['200' => ['description' => 'Pong']],
]);
$generator->registerRoute('POST', '/hidden', null, ['hidden' => true]);
$generator->addRoute(new OpenApiRoute('GET', '/extra', null, [
    'operationId' => 'extra',
    'responses' => ['200' => ['description' => 'OK']],
]));
$generator->addRouter($router);
```

Метаданные ручного маршрута поддерживают ключи: `operationId`, `summary`, `description`, `tags`, `deprecated`, `security`, `parameters`, `requestBody`, `responses`, `hidden`.

### Отдача JSON и Swagger UI

```php
use Renesans\OpenApi\OpenApiHandler;
use Renesans\OpenApi\SwaggerUiHandler;

$router->get('/openapi.json', new OpenApiHandler($generator));
$router->get('/docs', new SwaggerUiHandler('/openapi.json', 'API Documentation'));
```

`OpenApiHandler` принимает `Document`, `OpenApi` (включая `OpenApiBuilder`) или `OpenApiGenerator`, отвечает `200` с `Content-Type: application/json; charset=utf-8`, поддерживает `GET`/`HEAD`, на остальные методы возвращает `405` с `Allow: GET, HEAD`. `SwaggerUiHandler` отдаёт HTML с CDN Swagger UI, зафиксированным на точной версии `swagger-ui-dist@5.36.0` с SRI (`integrity` + `crossorigin="anonymous"`), экранирует заголовок и URL спецификации, также поддерживает `GET`/`HEAD`.

`OpenApiBuilder`/`OpenApi` можно использовать без генератора:

```php
use Renesans\OpenApi\OpenApiBuilder;
use Renesans\OpenApi\SecurityScheme;

$builder = new OpenApiBuilder('Manual API', '1.0.0', 'Описание');
$builder
    ->info('Manual API', '1.2.0', 'Описание')
    ->server('https://api.example.com', 'Production')
    ->tag('users', 'Пользователи')
    ->securityScheme('apiKey', SecurityScheme::apiKey('X-API-Key', 'header', 'Ключ'))
    ->securityScheme('bearer', SecurityScheme::bearer('JWT'))
    ->securityScheme('basic', SecurityScheme::basic())
    ->securityScheme('oauth', SecurityScheme::oauth2([
        'clientCredentials' => ['tokenUrl' => '/oauth/token', 'scopes' => ['read' => 'Read']],
    ]))
    ->securityScheme('oidc', SecurityScheme::oidc('https://id.example.com/.well-known/openid-configuration'))
    ->defaultSecurity([['bearer' => []]])
    ->schema('Extra', ['type' => 'object', 'properties' => ['x' => ['type' => 'string']]])
    ->componentResponse('NotFound', ['description' => 'Not found'])
    ->componentParameter('Page', ['name' => 'page', 'in' => 'query', 'schema' => ['type' => 'integer']])
    ->path('/users', 'GET', [
        'operationId' => 'listUsers',
        'responses' => ['200' => ['description' => 'OK']],
    ]);

$document = $builder->build();
$array = $builder->toArray();
$json = $builder->toJson();
```

`Document::toJson(int $flags = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE): string` и `OpenApi::toJson()/toArray()` детерминированы: повторный вызов возвращает тот же результат, порядок ключей сохраняется.

## Атрибуты

Все атрибуты находятся в `Renesans\OpenApi\Attribute`.

| Атрибут | Цель | Назначение |
| --- | --- | --- |
| `ApiSchema(name, title, description, example, deprecated, additionalProperties)` | класс | Метаданные компонента-схемы: имя компонента, title/description/example/deprecated/additionalProperties. |
| `ApiProperty(name, description, type, format, example, default, enum, nullable, required, readOnly, writeOnly, deprecated)` | свойство/параметр | Переопределение имени и метаданных свойства схемы. |
| `ApiHide()` | класс, метод, свойство, параметр | Исключает свойство из схемы, метод/класс контроллера — из документа. |
| `ApiOperation(operationId, summary, description, tags, deprecated, security)` | метод | Метаданные операции. `security: []` отключает безопасность для операции; `null` — использовать `ApiSecurity`/глобальную. |
| `ApiTag(name, description)` | класс, метод (повторяемый) | Теги операции; теги класса используются как значения по умолчанию. |
| `ApiParam(name, in, description, required, type, format, default, example, enum, schema, deprecated)` | класс, метод, параметр, свойство (повторяемый) | Параметр `path`/`query`/`header`/`cookie`. Если `in: null`: путь при совпадении имени с path-параметром, иначе `query`. Поддерживает raw `schema`. |
| `ApiRequestBody(description, required, contentType, type, schema, example)` | класс, метод, параметр | Описание тела запроса. Тип берётся из DTO-параметра, либо из `type`/`schema`. |
| `ApiResponse(status, description, type, contentType, schema, headers, example)` | класс, метод (повторяемый) | Явный ответ; `type` — FQCN DTO или встроенный тип; `headers` — карта заголовков OpenAPI. |
| `ApiResponses(responses)` | класс, метод | Контейнер списка `ApiResponse`. |
| `ApiSecurity(name, scopes)` | класс, метод (повторяемый) | Требования безопасности операции; метод переопределяет класс. |
| `ApiExample(value, name, summary, description)` | класс, свойство, параметр (повторяемый) | Пример значения свойства/параметра. |

### Извлечение операций из контроллера

- `ServerRequestInterface`/`RequestInterface` параметры игнорируются.
- DTO-параметр (класс, не enum и не `DateTimeInterface`) становится `requestBody` с `content: application/json`; `#[ApiRequestBody]` на методе/параметре переопределяет описание, `required`, `contentType`, тип или схему.
- Возвращаемый DTO: `POST` → `201 Created`, остальные методы → `200 OK`, `content: application/json` со схемой `$ref`. `void`/`never`/отсутствие типа → `204 No Content`. `ResponseInterface` → `200 OK` без схемы содержимого (если нет явных `ApiResponse`).
- Скалярные параметры контроллера без `#[ApiParam]`: path-параметр (если имя есть в пути), иначе query-параметр; учитываются `required`, default и nullable.
- Неподдерживаемые/неразрешимые типы не роняют генерацию в нестрогом режиме: возвращается пустая схема `[]` и добавляется диагностика `SchemaDiagnostic`.

## Схемы и маппинг валидации

`SchemaGenerator(?ReflectionCache $reflection = null, bool $strict = false)` использует `ReflectionCache` и атрибуты serializer/validation. Публичные методы: `schemaForClass(string $class)`, `schemaForTypeName(string $type)`, `schemaForTypeMetadata(TypeMetadata $type, ?string $docType = null, ?string $contextClass = null)`, `components()`, `diagnostics()`, `componentName(string $class)`, `setStrict(bool)`.

### Встроенные типы и PHPDoc

| PHP | OpenAPI |
| --- | --- |
| `string`, `int`/`integer`, `float`/`double`, `bool`, `null` | `string`, `integer`, `number`, `boolean`, `null` |
| `array`, `iterable`, `list<T>`, `T[]`, `array<T>` | `type: array`, `items: <T>` |
| `array<string, T>` / `array<non-empty-string, T>` | `type: object`, `additionalProperties: <T>` |
| `array<int, T>` | `type: array`, `items: <T>` |
| `DateTimeInterface`, `DateTime`, `DateTimeImmutable` | `type: string`, `format: date-time` |
| backed enum (`BackedEnum`) | `type: string`/`integer`, `enum: [...]` |
| `mixed` | пустая схема `[]` |
| `?T`, `T\|null` | схема `T` + `nullable: true` |
| `T\|U` (несколько non-null) | `oneOf` |
| `A&B` | `allOf` |

Generics читаются из `@var` свойства, а для promoted-свойств также из `@param` конструктора. Вложенные DTO регистрируются в `components.schemas` и получают `$ref`. Самоссылки и рекурсивные типы защищены: повторный класс сразу возвращает `$ref`.

### Атрибуты сериализации

| Атрибут | Маппинг |
| --- | --- |
| `SerializedName(name)` | имя свойства в схеме (приоритет у `ApiProperty::name`) |
| `Ignore`, `ApiHide` | свойство исключается |
| `DateTimeFormat(format)` | для `date-time`: `Y-m-d` → `format: date`, `H:i:s` → `format: time`, иначе `x-php-format` |
| `CollectionOf`, `Xml*` | не влияют на JSON-схему |

### Ограничения валидации

| Атрибут | Маппинг |
| --- | --- |
| `Required` | свойство добавляется в `required` |
| `NotBlank` | свойство в `required`, `minLength: 1` |
| `Length(min, max)` | `minLength`, `maxLength` |
| `Range(min, max)` | `minimum`, `maximum` |
| `Email` | `format: email` |
| `Url` | `format: uri` |
| `Regex(pattern)` | `pattern` (PHP-разделители снимаются) |
| `Choice(choices)` | `enum` |
| `Integer` | `type: integer` |
| `Numeric` | `type: number` |
| `Positive(allowZero)` | `exclusiveMinimum: 0` или `minimum: 0` при `allowZero: true` |
| `Boolean` | `type: boolean` |
| `DateTime` | `type: string`, `format: date-time` |
| `Uuid` | `format: uuid` |
| `Count(min, max)` | `minItems` (если `min > 0`), `maxItems` |
| `Each(constraints)` | ограничения применяются к `items` |
| `Valid` | вложенная схема `$ref` без изменений |
| `Groups` | не отображается в OpenAPI |

Свойство считается `required`, если есть `Required`/`NotBlank`, либо тип не nullable и у свойства/constructor-параметра нет значения по умолчанию; `ApiProperty(required: ...)` переопределяет это правило. Значения по умолчанию (скаляры, массивы, backed enum) попадают в `default`.

### Ошибки и строгий режим

В нестрогом режиме (`strict: false`) неизвестный класс/тип или unit-enum возвращает `[]` и записывает `SchemaDiagnostic` в `diagnostics()`. В строгом режиме (`strict: true` или `setStrict(true)`) выбрасывается `Renesans\OpenApi\SchemaGenerationException` (также доступен подкласс `Renesans\OpenApi\Exception\SchemaGenerationException`).

## Безопасность

`SecurityScheme` предоставляет фабрики:

```php
SecurityScheme::apiKey(string $name, string $in = 'header', ?string $description = null);
SecurityScheme::http(string $scheme, ?string $bearerFormat = null, ?string $description = null);
SecurityScheme::bearer(?string $bearerFormat = null, ?string $description = null);
SecurityScheme::basic(?string $description = null);
SecurityScheme::oauth2(array $flows, ?string $description = null);
SecurityScheme::oidc(string $openIdConnectUrl, ?string $description = null);
```

Схемы добавляются в `components.securitySchemes`. Требования операции задаются `#[ApiSecurity(name, scopes)]` (класс/метод) или `ApiOperation(security: [...])`; глобальные требования — `defaultSecurity([...])`. `ApiOperation(security: [])` явно отключает безопасность для операции.

## Валидация документа

```php
use Renesans\OpenApi\OpenApiValidator;

$result = (new OpenApiValidator())->validate($document);
if (!$result->isValid()) {
    foreach ($result->errors() as $error) {
        // ...
    }
}
foreach ($result->warnings() as $warning) {
    // ...
}
```

`validate(Document|array $document): ValidationResult` проверяет:

- `openapi` = `3.1.0`, наличие `info.title`/`info.version`;
- `paths` начинаются с `/`, допустимые HTTP-методы, уникальность `operationId`, наличие `responses` и `description` у ответов;
- корректность параметров (`name`, `in`, `required: true` для path, объявление всех `{param}` пути);
- схемы компонентов: допустимые `type`, `properties`/`items`/`additionalProperties`/`oneOf`/`anyOf`/`allOf`, `required` только для объявленных свойств;
- существование всех внутренних `$ref` (`#/...`), `components.securitySchemes[].type`;
- предупреждения: отсутствие `operationId`, внешние `$ref`.

`ValidationResult` содержит `errors(): list<string>`, `warnings(): list<string>`, `isValid()`, `hasWarnings()` и публичные свойства `$errors`/`$warnings`.

## Runtime-валидация запросов и ответов

`OpenApiRequestValidator` валидирует входящие PSR-7 запросы (и опционально ответы) по OpenAPI 3.1 документу. Источником может быть `Document`, `OpenApi`, `OpenApiGenerator`, массив документа, JSON-строка или путь к JSON-файлу:

```php
use Renesans\OpenApi\OpenApiRequestValidator;

$validator = new OpenApiRequestValidator($document); // Document|OpenApi|OpenApiGenerator|array|string
$validator = OpenApiRequestValidator::fromJsonFile('/path/openapi.json', '/tmp/openapi-cache');
$validator = OpenApiRequestValidator::fromRouter($router); // генерация через OpenApiGenerator::fromRouter()

$result = $validator->validate($request);

if (!$result->isValid()) {
    foreach ($result->errors() as $error) {
        // $error->location (path|query|header|cookie|body|response)
        // $error->pointer  (JSON Pointer, например /body/address/city)
        // $error->field    (dotted, например body.address.city)
        // $error->message
    }

    $errorsByField = $result->errorsByField(); // ['body.email' => ['Value "bad" ...']]
}
```

Что поддерживается:

- сопоставление path+method с шаблонами `{param}` (статические пути приоритетнее шаблонов, для `HEAD` допускается `GET`-операция);
- path/query/header/cookie параметры: `required`, `type` (скаляр/массив), `format`, `enum`, `minimum`/`maximum`, `exclusiveMinimum`/`exclusiveMaximum`, `minLength`/`maxLength`, `pattern`, `minItems`/`maxItems`, `uniqueItems`; query/header/path массивы `form`/`simple` (включая `explode` и `spaceDelimited`/`pipeDelimited`), cookie из `getCookieParams()` или заголовка `Cookie`;
- JSON body: `requestBody.required`, media type `application/json` и `application/*+json`, `$ref` (`#/components/schemas/...`), `type` (включая массивы типов и `nullable`), `properties`/`required`/`additionalProperties`/`items`, `enum`/`const`, `oneOf`/`anyOf`/`allOf`/`not`, форматы `email`/`uuid`/`date`/`date-time`/`uri`/`ipv4`/`ipv6`/`hostname`;
- чтение тела запроса не ломает поток: для seekable-потока позиция восстанавливается, для не-seekable тело пересоздаётся и возвращается в `$result->request`;
- счётные query-параметры с дублирующимися значениями отклоняются (массивы валидируют все значения); используется нормализованный `getQueryParams()`, а дубликаты скалярных параметров проверяются по сырому query;
- `validateResponse($request, $response)` проверяет статус (точный код, `2XX`-диапазон, `default`), задокументированный media type и JSON-схему ответа; несоответствующий `Content-Type` и non-seekable JSON-ответ дают ошибку, пропуск не-JSON/схемы/стриминга возвращает предупреждения (`warnings()`), которые middleware пишет в логгер;
- если маршрут/метод отсутствует в документе, результат валидатора имеет `matched=false` и `isValid()=true`, а middleware по умолчанию отклоняет такой запрос (`allowUndocumentedRoutes: true` отключает проверку);
- для JSON-файла можно указать `compiledCacheDirectory`: документ кешируется в JSON-файл `openapi-<sha1>.json` с SHA-256 исходника и версией формата (каталог `0700`, файл `0600`, без symlink/чужих владельцев, без исполнения PHP-кода) и переиспользуется только пока содержимое исходника совпадает.

### OpenApiValidationMiddleware

```php
use Psr\Log\LoggerInterface;
use Renesans\OpenApi\OpenApiValidationMiddleware;
use Renesans\OpenApi\OpenApiValidationOptions;

$middleware = new OpenApiValidationMiddleware(
    document: $document, // или OpenApiRequestValidator/Document/OpenApiGenerator/array/JSON-файл
    options: new OpenApiValidationOptions(
        mode: OpenApiValidationOptions::MODE_ENFORCE, // 'enforce' | 'log'
        validateResponse: true,
        ignorePaths: ['/health', '/docs*'],
        ignoreMethods: ['OPTIONS'],
        statusCode: 400, // можно 422
        failureHandler: static function ($result, $request) use ($problemDetails): ResponseInterface {
            return $problemDetails->create(422, 'Validation failed', $result->errorsByField());
        },
        compiledCacheDirectory: '/tmp/openapi-cache',
        allowUndocumentedRoutes: false,
    ),
    logger: $psr3Logger, // Psr\Log\LoggerInterface|null
);

$server->use($middleware);
// или опции массивом:
$middleware = new OpenApiValidationMiddleware($document, [
    'mode' => 'log',
    'validate_response' => true,
    'ignore_paths' => ['/health*'],
    'ignore_methods' => ['OPTIONS'],
]);
```

Поведение:

- `enforce`: при ошибке запроса возвращает `400` (или настроенный `statusCode`) с `Content-Type: application/problem+json` (`Renesans\Http\Error\ProblemDetails`), поля ошибок — в `errors`; `failureHandler($result, $request)` может вернуть свой `ResponseInterface`; при ошибке валидации ответа возвращается обобщённый `500` Problem Details без внутренних подробностей (детали ошибок пишутся в логгер).
- `log`: пишет `warning` в логгер (если передан) с контекстом `errors` и пропускает запрос/ответ дальше без изменений.
- `ignorePaths` поддерживает `*` (например `/docs*`), `ignoreMethods` регистронезависимы.
- `OpenApiValidationMiddleware::validator()`/`options()` дают доступ к скомпилированному валидатору и опциям; валидатор компилирует таблицу путей один раз при создании, а готовый `OpenApiRequestValidator` можно переиспользовать между запросами.

## Ограничения

- Runtime-валидация тел поддерживает только JSON-медиатипы; `multipart/form-data`, `application/x-www-form-urlencoded` и иные тела пропускаются (параметры path/query/header/cookie валидируются всегда).
- Query/header/path массивы поддерживают стили `form`/`simple` (и `spaceDelimited`/`pipeDelimited`); `deepObject`-объекты в query не разворачиваются.
- `OpenApiValidationMiddleware` требует `psr/log` для типизированного логгера (`Psr\Log\LoggerInterface`); без логгера логирование отключено.
- Генерация маршрутов из `Renesans\Http\Router` использует рефлексию приватного свойства `routes`; при изменении внутреннего устройства роутера потребуется обновить `RouteRegistry`. Публичный API роутера не изменяется.
- `nullable` представлен ключом `nullable: true` (совместимо с большинством инструментов; в OpenAPI 3.1 также допустимы `type: [T, null]`/`oneOf`).
- Unit-enum не поддерживаются (используйте backed enum).
- Поддерживаются простые PHPDoc-формы generics (`@var`, `@param` конструктора); сложные шаблоны/условные типы PHPStan не разбираются.
- `Xml*`/`CollectionOf` атрибуты serializer и `Groups` валидации не отображаются в OpenAPI.
- `headers` в `ApiResponse` передаются как готовые OpenAPI-объекты заголовков.
- Маршрут `ANY`/`*` разворачивается в `GET`, `POST`, `PUT`, `PATCH`, `DELETE`.
- `OpenApiHandler`/`SwaggerUiHandler` не проверяют путь запроса — их нужно монтировать в роутере на нужный URL.

## Тесты

```bash
docker compose exec -T php ./vendor/bin/phpunit --testsuite OpenApi
docker compose exec -T php ./vendor/bin/phpstan analyse --memory-limit=1G packages/openapi
```

Тесты покрывают генерацию схем (скаляры, nullable, union, enum, date-time, generics, вложенные/рекурсивные DTO), атрибуты serializer и validation, OpenAPI-атрибуты, извлечение маршрутов из `Router`, контроллеры/`__invoke`/замыкания, request body/response/204/множественные ответы, security schemes, builder/info/servers/tags, детерминированный JSON, валидатор (happy path и ошибки), обработчики JSON/Swagger UI, экранирование HTML и строгий/нестрогий режимы `SchemaGenerator`.
