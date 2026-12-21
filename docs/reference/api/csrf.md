# Пакет `renesans/csrf`

> Сгенерировано `scripts/generate-api-reference.php`. Не редактируйте вручную.

[← API Reference](index.md)

Namespace: `Renesans\Csrf`. Публичных типов: 7.

## `Renesans\Csrf\CsrfException`

**class** · namespace `Renesans\Csrf`

- Наследует: `RuntimeException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Csrf\CsrfMiddleware`

**final class** · namespace `Renesans\Csrf`

- Реализует: `Psr\Http\Server\MiddlewareInterface`

**Cases / Constants**

- `public const string REASON_AMBIGUOUS_TOKEN = 'ambiguous_token'`
- `public const string REASON_INVALID_TOKEN = 'invalid_token'`
- `public const string REASON_MISSING_SESSION = 'missing_session'`
- `public const string REASON_MISSING_TOKEN = 'missing_token'`

**Methods**

- `public function __construct(Renesans\Csrf\CsrfOptions $options = new \Renesans\Csrf\CsrfOptions(...), ?Closure $failureHandler = null)`
- `public function getOptions(): Renesans\Csrf\CsrfOptions`
- `public static function hiddenInput(Renesans\Session\Session|Psr\Http\Message\ServerRequestInterface $source, ?string $name = null): string`
- `public function process(Psr\Http\Message\ServerRequestInterface $request, Psr\Http\Server\RequestHandlerInterface $handler): Psr\Http\Message\ResponseInterface`
- `public static function rotate(Psr\Http\Message\ServerRequestInterface $request): string`
- `public static function tokenFor(Renesans\Session\Session|Psr\Http\Message\ServerRequestInterface $source): string`
- `public static function tokenFromRequest(Psr\Http\Message\ServerRequestInterface $request): ?string`

## `Renesans\Csrf\CsrfOptions`

**final readonly class** · namespace `Renesans\Csrf`

**Properties**

- `public readonly ?Closure $skipWhen`
- `public readonly array $exceptPaths`
- `public readonly array $protectedMethods`
- `public readonly bool $acceptJsonToken`
- `public readonly int $failureStatusCode`
- `public readonly string $failureMessage`
- `public readonly string $fieldName`
- `public readonly string $headerName`

**Methods**

- `public function __construct(string $headerName = 'X-CSRF-Token', string $fieldName = '_token', array $protectedMethods = [0 => 'POST', 1 => 'PUT', 2 => 'PATCH', 3 => 'DELETE'], array $exceptPaths = [], ?Closure $skipWhen = null, bool $acceptJsonToken = false, int $failureStatusCode = 403, string $failureMessage = 'Invalid CSRF token')`
- `public static function default(): Renesans\Csrf\CsrfOptions`

## `Renesans\Csrf\CsrfServiceProvider`

**final class** · namespace `Renesans\Csrf`

- Реализует: `Renesans\Application\ServiceProviderInterface`

**Methods**

- `public function boot(Renesans\Application\Application $app): void`
- `public function register(Renesans\Application\Application $app): void`

## `Renesans\Csrf\CsrfToken`

**final readonly class** · namespace `Renesans\Csrf`

- Реализует: `Stringable`

**Properties**

- `public readonly string $value`

**Methods**

- `public function __construct(string $value)`
- `public function __toString(): string`

## `Renesans\Csrf\CsrfTokenManager`

**final class** · namespace `Renesans\Csrf`

**Methods**

- `public function regenerate(Psr\Http\Message\ServerRequestInterface $request): string`
- `public function session(Psr\Http\Message\ServerRequestInterface $request): Renesans\Session\Session`
- `public function token(Psr\Http\Message\ServerRequestInterface $request): string`
- `public function verify(Psr\Http\Message\ServerRequestInterface $request, ?string $token): bool`

## `Renesans\Csrf\MissingSessionException`

**final class** · namespace `Renesans\Csrf`

- Наследует: `Renesans\Csrf\CsrfException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

