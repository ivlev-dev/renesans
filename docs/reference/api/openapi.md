# Пакет `renesans/openapi`

> Сгенерировано `scripts/generate-api-reference.php`. Не редактируйте вручную.

[← API Reference](index.md)

Namespace: `Renesans\OpenApi`, `Renesans\OpenApi\Attribute`, `Renesans\OpenApi\Exception`, `Renesans\OpenApi\Validation`. Публичных типов: 33.

## `Renesans\OpenApi\Attribute\ApiExample`

**final readonly class** · namespace `Renesans\OpenApi\Attribute`

**Properties**

- `public readonly ?string $description`
- `public readonly ?string $name`
- `public readonly ?string $summary`
- `public readonly mixed $value`

**Methods**

- `public function __construct(mixed $value, ?string $name = null, ?string $summary = null, ?string $description = null)`

## `Renesans\OpenApi\Attribute\ApiHide`

**final readonly class** · namespace `Renesans\OpenApi\Attribute`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\OpenApi\Attribute\ApiOperation`

**final readonly class** · namespace `Renesans\OpenApi\Attribute`

**Properties**

- `public readonly ?array $security`
- `public readonly ?string $description`
- `public readonly ?string $operationId`
- `public readonly ?string $summary`
- `public readonly array $tags`
- `public readonly bool $deprecated`

**Methods**

- `public function __construct(?string $operationId = null, ?string $summary = null, ?string $description = null, array $tags = [], bool $deprecated = false, ?array $security = null)`

## `Renesans\OpenApi\Attribute\ApiParam`

**final readonly class** · namespace `Renesans\OpenApi\Attribute`

**Properties**

- `public readonly ?array $enum`
- `public readonly ?array $schema`
- `public readonly ?bool $required`
- `public readonly ?string $description`
- `public readonly ?string $format`
- `public readonly ?string $in`
- `public readonly ?string $type`
- `public readonly bool $deprecated`
- `public readonly mixed $default`
- `public readonly mixed $example`
- `public readonly string $name`

**Methods**

- `public function __construct(string $name, ?string $in = null, ?string $description = null, ?bool $required = null, ?string $type = null, ?string $format = null, mixed $default = null, mixed $example = null, ?array $enum = null, ?array $schema = null, bool $deprecated = false)`

## `Renesans\OpenApi\Attribute\ApiProperty`

**final readonly class** · namespace `Renesans\OpenApi\Attribute`

**Properties**

- `public readonly ?array $enum`
- `public readonly ?bool $deprecated`
- `public readonly ?bool $nullable`
- `public readonly ?bool $readOnly`
- `public readonly ?bool $required`
- `public readonly ?bool $writeOnly`
- `public readonly ?string $description`
- `public readonly ?string $format`
- `public readonly ?string $name`
- `public readonly ?string $type`
- `public readonly mixed $default`
- `public readonly mixed $example`

**Methods**

- `public function __construct(?string $name = null, ?string $description = null, ?string $type = null, ?string $format = null, mixed $example = null, mixed $default = null, ?array $enum = null, ?bool $nullable = null, ?bool $required = null, ?bool $readOnly = null, ?bool $writeOnly = null, ?bool $deprecated = null)`

## `Renesans\OpenApi\Attribute\ApiRequestBody`

**final readonly class** · namespace `Renesans\OpenApi\Attribute`

**Properties**

- `public readonly ?array $schema`
- `public readonly ?string $description`
- `public readonly ?string $type`
- `public readonly bool $required`
- `public readonly mixed $example`
- `public readonly string $contentType`

**Methods**

- `public function __construct(?string $description = null, bool $required = true, string $contentType = 'application/json', ?string $type = null, ?array $schema = null, mixed $example = null)`

## `Renesans\OpenApi\Attribute\ApiResponse`

**final readonly class** · namespace `Renesans\OpenApi\Attribute`

**Properties**

- `public readonly ?array $schema`
- `public readonly ?string $type`
- `public readonly array $headers`
- `public readonly mixed $example`
- `public readonly string $contentType`
- `public readonly string $description`
- `public readonly string|int $status`

**Methods**

- `public function __construct(string|int $status = 200, string $description = '', ?string $type = null, string $contentType = 'application/json', ?array $schema = null, array $headers = [], mixed $example = null)`

## `Renesans\OpenApi\Attribute\ApiResponses`

**final readonly class** · namespace `Renesans\OpenApi\Attribute`

**Properties**

- `public readonly array $responses`

**Methods**

- `public function __construct(array $responses)`

## `Renesans\OpenApi\Attribute\ApiSchema`

**final readonly class** · namespace `Renesans\OpenApi\Attribute`

**Properties**

- `public readonly ?bool $deprecated`
- `public readonly ?string $description`
- `public readonly ?string $name`
- `public readonly ?string $title`
- `public readonly array|bool|null $additionalProperties`
- `public readonly mixed $example`

**Methods**

- `public function __construct(?string $name = null, ?string $title = null, ?string $description = null, mixed $example = null, ?bool $deprecated = null, array|bool|null $additionalProperties = null)`

## `Renesans\OpenApi\Attribute\ApiSecurity`

**final readonly class** · namespace `Renesans\OpenApi\Attribute`

**Properties**

- `public readonly array $scopes`
- `public readonly string $name`

**Methods**

- `public function __construct(string $name, array $scopes = [])`

## `Renesans\OpenApi\Attribute\ApiTag`

**final readonly class** · namespace `Renesans\OpenApi\Attribute`

**Properties**

- `public readonly ?string $description`
- `public readonly string $name`

**Methods**

- `public function __construct(string $name, ?string $description = null)`

## `Renesans\OpenApi\Document`

**final class** · namespace `Renesans\OpenApi`

- Реализует: `JsonSerializable`

**Methods**

- `public function __construct(array $data)`
- `public function getOpenApiVersion(): string`
- `public function jsonSerialize(): array`
- `public function toArray(): array`
- `public function toJson(int $flags = 448): string`

## `Renesans\OpenApi\Exception\SchemaGenerationException`

**class** · namespace `Renesans\OpenApi\Exception`

- Наследует: `Renesans\OpenApi\SchemaGenerationException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\OpenApi\OpenApi`

**class** · namespace `Renesans\OpenApi`

**Methods**

- `public function __construct(string $title = 'API', string $version = '1.0.0', ?string $description = null)`
- `public function build(): Renesans\OpenApi\Document`
- `public function componentParameter(string $name, array $parameter): static`
- `public function componentResponse(string $name, array $response): static`
- `public function componentSchemas(): array`
- `public function componentsSchema(string $name, array $schema): static`
- `public function defaultSecurity(array $requirements): static`
- `public function hasComponentSchema(string $name): bool`
- `public function info(string $title, string $version, ?string $description = null, ?string $termsOfService = null, ?array $contact = null, ?array $license = null): static`
- `public function operation(string $method, string $path, array $operation): static`
- `public function path(string $path, string $method, array $operation): static`
- `public function paths(): array`
- `public function schema(string $name, array $schema): static`
- `public function securityScheme(string $name, Renesans\OpenApi\SecurityScheme $scheme): static`
- `public function server(string $url, ?string $description = null, array $variables = []): static`
- `public function tag(string $name, ?string $description = null, ?array $externalDocs = null): static`
- `public function toArray(): array`
- `public function toJson(int $flags = 448): string`

## `Renesans\OpenApi\OpenApiBuilder`

**final class** · namespace `Renesans\OpenApi`

- Наследует: `Renesans\OpenApi\OpenApi`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\OpenApi\OpenApiGenerator`

**final class** · namespace `Renesans\OpenApi`

**Methods**

- `public function __construct(?Renesans\OpenApi\SchemaGenerator $schemaGenerator = null, ?Renesans\OpenApi\OpenApi $openApi = null)`
- `public function addRoute(Renesans\OpenApi\OpenApiRoute $route): Renesans\OpenApi\OpenApiGenerator`
- `public function addRouter(Renesans\Http\Router $router, ?callable $handlerMetadataResolver = null): Renesans\OpenApi\OpenApiGenerator`
- `public function builder(): Renesans\OpenApi\OpenApi`
- `public function componentParameter(string $name, array $parameter): Renesans\OpenApi\OpenApiGenerator`
- `public function componentResponse(string $name, array $response): Renesans\OpenApi\OpenApiGenerator`
- `public function componentSchema(string $name, array $schema): Renesans\OpenApi\OpenApiGenerator`
- `public function defaultSecurity(array $requirements): Renesans\OpenApi\OpenApiGenerator`
- `public static function fromRouter(Renesans\Http\Router $router, ?callable $handlerMetadataResolver = null): Renesans\OpenApi\OpenApiGenerator`
- `public function generate(): Renesans\OpenApi\Document`
- `public function info(string $title, string $version, ?string $description = null, ?string $termsOfService = null, ?array $contact = null, ?array $license = null): Renesans\OpenApi\OpenApiGenerator`
- `public function registerRoute(string $method, string $path, mixed $handler = null, array $metadata = []): Renesans\OpenApi\OpenApiGenerator`
- `public function route(string $method, string $path, mixed $handler = null, array $metadata = []): Renesans\OpenApi\OpenApiGenerator`
- `public function routes(): array`
- `public function schema(string $name, array $schema): Renesans\OpenApi\OpenApiGenerator`
- `public function schemaGenerator(): Renesans\OpenApi\SchemaGenerator`
- `public function securityScheme(string $name, Renesans\OpenApi\SecurityScheme $scheme): Renesans\OpenApi\OpenApiGenerator`
- `public function server(string $url, ?string $description = null, array $variables = []): Renesans\OpenApi\OpenApiGenerator`
- `public function tag(string $name, ?string $description = null, ?array $externalDocs = null): Renesans\OpenApi\OpenApiGenerator`
- `public function toArray(): array`
- `public function toJson(int $flags = 448): string`

## `Renesans\OpenApi\OpenApiHandler`

**final class** · namespace `Renesans\OpenApi`

- Реализует: `Psr\Http\Server\RequestHandlerInterface`

**Methods**

- `public function __construct(Renesans\OpenApi\Document|Renesans\OpenApi\OpenApi|Renesans\OpenApi\OpenApiGenerator $source, int $flags = 448)`
- `public function handle(Psr\Http\Message\ServerRequestInterface $request): Psr\Http\Message\ResponseInterface`

## `Renesans\OpenApi\OpenApiRequestValidator`

**final class** · namespace `Renesans\OpenApi`

Validates incoming PSR-7 requests (and optionally responses) against an OpenAPI 3.1 document.

**Methods**

- `public function __construct(Renesans\OpenApi\Document|Renesans\OpenApi\OpenApi|Renesans\OpenApi\OpenApiGenerator|array|string $source, ?string $compiledCacheDirectory = null)`
- `public function document(): array`
- `public static function fromArray(array $document, ?string $compiledCacheDirectory = null): Renesans\OpenApi\OpenApiRequestValidator`
- `public static function fromGenerator(Renesans\OpenApi\OpenApiGenerator $generator): Renesans\OpenApi\OpenApiRequestValidator`
- `public static function fromJsonFile(string $path, ?string $compiledCacheDirectory = null): Renesans\OpenApi\OpenApiRequestValidator`
- `public static function fromRouter(Renesans\Http\Router $router, ?callable $handlerMetadataResolver = null, ?string $compiledCacheDirectory = null): Renesans\OpenApi\OpenApiRequestValidator`
- `public function validate(Psr\Http\Message\ServerRequestInterface $request): Renesans\OpenApi\Validation\RequestValidationResult`
- `public function validateRequest(Psr\Http\Message\ServerRequestInterface $request): Renesans\OpenApi\Validation\RequestValidationResult`
- `public function validateResponse(Psr\Http\Message\ServerRequestInterface $request, Psr\Http\Message\ResponseInterface $response): Renesans\OpenApi\Validation\ResponseValidationResult`

## `Renesans\OpenApi\OpenApiRoute`

**final readonly class** · namespace `Renesans\OpenApi`

**Properties**

- `public readonly array $metadata`
- `public readonly mixed $handler`
- `public readonly string $method`
- `public readonly string $path`

**Methods**

- `public function __construct(string $method, string $path, mixed $handler = null, array $metadata = [])`
- `public function withMethod(string $method): Renesans\OpenApi\OpenApiRoute`

## `Renesans\OpenApi\OpenApiValidationMiddleware`

**final class** · namespace `Renesans\OpenApi`

PSR-15 middleware performing runtime request validation against an OpenAPI 3.1 document, with optional response validation.

- Реализует: `Psr\Http\Server\MiddlewareInterface`

**Methods**

- `public function __construct(Renesans\OpenApi\OpenApiRequestValidator|Renesans\OpenApi\Document|Renesans\OpenApi\OpenApi|Renesans\OpenApi\OpenApiGenerator|array|string $document, Renesans\OpenApi\OpenApiValidationOptions|array|null $options = null, ?Psr\Log\LoggerInterface $logger = null)`
- `public function options(): Renesans\OpenApi\OpenApiValidationOptions`
- `public function process(Psr\Http\Message\ServerRequestInterface $request, Psr\Http\Server\RequestHandlerInterface $handler): Psr\Http\Message\ResponseInterface`
- `public function validator(): Renesans\OpenApi\OpenApiRequestValidator`

## `Renesans\OpenApi\OpenApiValidationOptions`

**final readonly class** · namespace `Renesans\OpenApi`

**Cases / Constants**

- `public const string MODE_ENFORCE = 'enforce'`
- `public const string MODE_LOG = 'log'`

**Properties**

- `public readonly ?Closure $failureHandler`
- `public readonly ?string $compiledCacheDirectory`
- `public readonly array $ignoreMethods`
- `public readonly array $ignorePaths`
- `public readonly bool $allowUndocumentedRoutes`
- `public readonly bool $validateResponse`
- `public readonly int $statusCode`
- `public readonly string $mode`

**Methods**

- `public function __construct(string $mode = self::MODE_ENFORCE, bool $validateResponse = false, array $ignorePaths = [], array $ignoreMethods = [], int $statusCode = 400, ?callable $failureHandler = null, ?string $compiledCacheDirectory = null, bool $allowUndocumentedRoutes = false)`
- `public static function fromArray(array $options): Renesans\OpenApi\OpenApiValidationOptions`

## `Renesans\OpenApi\OpenApiValidator`

**final class** · namespace `Renesans\OpenApi`

**Methods**

- `public function validate(Renesans\OpenApi\Document|array $document): Renesans\OpenApi\ValidationResult`

## `Renesans\OpenApi\RouteRegistry`

**final class** · namespace `Renesans\OpenApi`

**Methods**

- `public function add(string $method, string $path, mixed $handler = null, array $metadata = []): Renesans\OpenApi\RouteRegistry`
- `public function addRoute(Renesans\OpenApi\OpenApiRoute $route): Renesans\OpenApi\RouteRegistry`
- `public static function fromRouter(Renesans\Http\Router $router, ?callable $handlerMetadataResolver = null): Renesans\OpenApi\RouteRegistry`
- `public function routes(): array`

## `Renesans\OpenApi\SchemaDiagnostic`

**final readonly class** · namespace `Renesans\OpenApi`

**Properties**

- `public readonly string $message`
- `public readonly string $subject`

**Methods**

- `public function __construct(string $subject, string $message)`

## `Renesans\OpenApi\SchemaGenerationException`

**class** · namespace `Renesans\OpenApi`

- Наследует: `RuntimeException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\OpenApi\SchemaGenerator`

**final class** · namespace `Renesans\OpenApi`

**Methods**

- `public function __construct(?Renesans\Reflection\ReflectionCache $reflection = null, bool $strict = false)`
- `public function componentName(string $class): ?string`
- `public function components(): array`
- `public function diagnostics(): array`
- `public function isStrict(): bool`
- `public function reflectionCache(): Renesans\Reflection\ReflectionCache`
- `public function schemaForClass(string $class): array`
- `public function schemaForTypeMetadata(Renesans\Reflection\TypeMetadata $type, ?string $docType = null, ?string $contextClass = null): array`
- `public function schemaForTypeName(string $type): array`
- `public function setStrict(bool $strict): Renesans\OpenApi\SchemaGenerator`

## `Renesans\OpenApi\SecurityScheme`

**final class** · namespace `Renesans\OpenApi`

**Methods**

- `public static function apiKey(string $name, string $in = 'header', ?string $description = null): Renesans\OpenApi\SecurityScheme`
- `public static function basic(?string $description = null): Renesans\OpenApi\SecurityScheme`
- `public static function bearer(?string $bearerFormat = null, ?string $description = null): Renesans\OpenApi\SecurityScheme`
- `public static function http(string $scheme, ?string $bearerFormat = null, ?string $description = null): Renesans\OpenApi\SecurityScheme`
- `public static function oauth2(array $flows, ?string $description = null): Renesans\OpenApi\SecurityScheme`
- `public static function oidc(string $openIdConnectUrl, ?string $description = null): Renesans\OpenApi\SecurityScheme`
- `public function toArray(): array`

## `Renesans\OpenApi\SwaggerUiHandler`

**final class** · namespace `Renesans\OpenApi`

- Реализует: `Psr\Http\Server\RequestHandlerInterface`

**Methods**

- `public function __construct(string $specUrl = '/openapi.json', string $title = 'API Documentation')`
- `public function handle(Psr\Http\Message\ServerRequestInterface $request): Psr\Http\Message\ResponseInterface`
- `public function render(): string`

## `Renesans\OpenApi\ValidationResult`

**final readonly class** · namespace `Renesans\OpenApi`

**Properties**

- `public readonly array $errors`
- `public readonly array $warnings`

**Methods**

- `public function __construct(array $errors = [], array $warnings = [])`
- `public function errors(): array`
- `public function hasWarnings(): bool`
- `public function isValid(): bool`
- `public function warnings(): array`

## `Renesans\OpenApi\Validation\JsonSchemaValidator`

**final class** · namespace `Renesans\OpenApi\Validation`

Minimal JSON Schema / OpenAPI 3.1 schema validator used at runtime. Supports local $ref resolution, type (including type arrays and nullable), string/number/array/object constraints, enum/const and oneOf/anyOf/allOf/not.

**Methods**

- `public function __construct(array $document)`
- `public function isNullable(array $schema): bool`
- `public function resolveSchema(array $schema): array`
- `public function types(array $schema): array` — Returns the declared JSON types, resolving $ref and flattening type arrays.
- `public function validate(mixed $value, array $schema, string $pointer = '', string $field = ''): array`

## `Renesans\OpenApi\Validation\RequestValidationResult`

**final readonly class** · namespace `Renesans\OpenApi\Validation`

**Properties**

- `public readonly ?string $method`
- `public readonly ?string $operationId`
- `public readonly ?string $pathTemplate`
- `public readonly Psr\Http\Message\ServerRequestInterface $request`
- `public readonly array $errors`
- `public readonly bool $matched`

**Methods**

- `public function __construct(bool $matched, ?string $operationId, ?string $pathTemplate, ?string $method, array $errors, Psr\Http\Message\ServerRequestInterface $request)`
- `public function errors(): array`
- `public function errorsByField(): array` — Builds a field =&gt; messages map compatible with RFC 9457 Problem Details.
- `public function isValid(): bool`

## `Renesans\OpenApi\Validation\ResponseValidationResult`

**final readonly class** · namespace `Renesans\OpenApi\Validation`

**Properties**

- `public readonly ?string $method`
- `public readonly ?string $operationId`
- `public readonly ?string $pathTemplate`
- `public readonly array $errors`
- `public readonly array $warnings`
- `public readonly bool $matched`
- `public readonly int $status`

**Methods**

- `public function __construct(bool $matched, ?string $operationId, ?string $pathTemplate, ?string $method, int $status, array $errors, array $warnings = [])`
- `public function errors(): array`
- `public function errorsByField(): array`
- `public function isValid(): bool`
- `public function warnings(): array`

## `Renesans\OpenApi\Validation\ValidationError`

**final readonly class** · namespace `Renesans\OpenApi\Validation`

A single runtime validation error with both a JSON Pointer into the request/response payload and a dotted field name suitable for form-like error maps (e.g. "body.user.email" or "query.page").

- Реализует: `JsonSerializable`

**Cases / Constants**

- `public const string LOCATION_BODY = 'body'`
- `public const string LOCATION_COOKIE = 'cookie'`
- `public const string LOCATION_HEADER = 'header'`
- `public const string LOCATION_PATH = 'path'`
- `public const string LOCATION_QUERY = 'query'`
- `public const string LOCATION_RESPONSE = 'response'`
- `public const string LOCATION_ROUTE = 'route'`

**Properties**

- `public readonly string $field`
- `public readonly string $location`
- `public readonly string $message`
- `public readonly string $pointer`

**Methods**

- `public function __construct(string $location, string $pointer, string $field, string $message)`
- `public function jsonSerialize(): array`
- `public function toArray(): array`

