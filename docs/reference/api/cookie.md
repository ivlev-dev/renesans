# Пакет `renesans/cookie`

> Сгенерировано `scripts/generate-api-reference.php`. Не редактируйте вручную.

[← API Reference](index.md)

Namespace: `Renesans\Cookie`. Публичных типов: 10.

## `Renesans\Cookie\Cookie`

**final readonly class** · namespace `Renesans\Cookie`

**Properties**

- `public readonly ?DateTimeImmutable $expiresAt`
- `public readonly ?int $maxAge`
- `public readonly ?string $domain`
- `public readonly Renesans\Cookie\SameSite $sameSite`
- `public readonly bool $httpOnly`
- `public readonly bool $partitioned`
- `public readonly bool $secure`
- `public readonly string $name`
- `public readonly string $path`
- `public readonly string $value`

**Methods**

- `public function __construct(string $name, string $value = '', ?DateTimeImmutable $expiresAt = null, ?int $maxAge = null, string $path = '/', ?string $domain = null, bool $secure = true, bool $httpOnly = true, Renesans\Cookie\SameSite $sameSite = Renesans\Cookie\SameSite::Lax, bool $partitioned = false)`
- `public function isDeleted(): bool`
- `public function isExpired(?int $now = null): bool`
- `public function toSetCookieHeader(): string`
- `public function withDomain(?string $domain): Renesans\Cookie\Cookie`
- `public function withExpiresAt(?DateTimeImmutable $expiresAt): Renesans\Cookie\Cookie`
- `public function withHttpOnly(bool $httpOnly): Renesans\Cookie\Cookie`
- `public function withMaxAge(?int $maxAge): Renesans\Cookie\Cookie`
- `public function withPartitioned(bool $partitioned): Renesans\Cookie\Cookie`
- `public function withPath(string $path): Renesans\Cookie\Cookie`
- `public function withSameSite(Renesans\Cookie\SameSite $sameSite): Renesans\Cookie\Cookie`
- `public function withSecure(bool $secure): Renesans\Cookie\Cookie`
- `public function withValue(string $value): Renesans\Cookie\Cookie`

## `Renesans\Cookie\CookieException`

**class** · namespace `Renesans\Cookie`

- Наследует: `RuntimeException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Cookie\CookieFormatter`

**final class** · namespace `Renesans\Cookie`

**Methods**

- `public function build(Renesans\Cookie\Cookie $cookie): string`

## `Renesans\Cookie\CookieJar`

**final class** · namespace `Renesans\Cookie`

**Methods**

- `public function __construct(?Renesans\Cookie\CookieFormatter $formatter = null)`
- `public function all(): array`
- `public function applyTo(Psr\Http\Message\ResponseInterface $response): Psr\Http\Message\ResponseInterface`
- `public function clear(): void`
- `public function count(): int`
- `public function get(string $name, string $path = '/', ?string $domain = null): ?Renesans\Cookie\Cookie`
- `public function has(string $name, string $path = '/', ?string $domain = null): bool`
- `public function remove(string $name, string $path = '/', ?string $domain = null): Renesans\Cookie\CookieJar`
- `public function set(Renesans\Cookie\Cookie $cookie): Renesans\Cookie\CookieJar`

## `Renesans\Cookie\CookieMiddleware`

**final class** · namespace `Renesans\Cookie`

- Реализует: `Psr\Http\Server\MiddlewareInterface`

**Methods**

- `public static function jarFromRequest(Psr\Http\Message\ServerRequestInterface $request): ?Renesans\Cookie\CookieJar`
- `public function process(Psr\Http\Message\ServerRequestInterface $request, Psr\Http\Server\RequestHandlerInterface $handler): Psr\Http\Message\ResponseInterface`

## `Renesans\Cookie\CookieParser`

**final class** · namespace `Renesans\Cookie`

**Methods**

- `public function fromRequest(Psr\Http\Message\ServerRequestInterface $request): array`
- `public function parseCookieHeader(string $header): array`
- `public function parseSetCookieHeader(string $header): ?Renesans\Cookie\Cookie`

## `Renesans\Cookie\CookieSignatureException`

**class** · namespace `Renesans\Cookie`

- Наследует: `Renesans\Cookie\CookieException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Cookie\CookieSigner`

**final class** · namespace `Renesans\Cookie`

**Methods**

- `public function __construct(array|string $secrets, bool $allowLegacyV1 = false, ?int $legacyV1Until = null)`
- `public function sign(string $value, int $ttlSeconds = 0, ?int $now = null, string $context = ''): string`
- `public function signCookie(Renesans\Cookie\Cookie $cookie, int $ttlSeconds = 0, ?int $now = null, string $purpose = ''): Renesans\Cookie\Cookie`
- `public function unsign(string $signed, ?int $now = null, string $context = ''): string`
- `public function verify(string $signed, ?int $now = null, string $context = ''): ?string`
- `public function verifyCookie(Renesans\Cookie\Cookie $cookie, ?int $now = null, string $purpose = ''): ?string`

## `Renesans\Cookie\InvalidCookieException`

**class** · namespace `Renesans\Cookie`

- Наследует: `Renesans\Cookie\CookieException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Cookie\SameSite`

**final enum** · namespace `Renesans\Cookie`

- Реализует: `BackedEnum`, `UnitEnum`

**Properties**

- `public readonly string $name`
- `public readonly string $value`

**Methods**

- `public static function cases(): array`
- `public static function from(string|int $value): static`
- `public static function tryFrom(string|int $value): ?static`

