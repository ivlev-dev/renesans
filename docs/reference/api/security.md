# Пакет `renesans/security`

> Сгенерировано `scripts/generate-api-reference.php`. Не редактируйте вручную.

[← API Reference](index.md)

Namespace: `Renesans\Security`. Публичных типов: 24.

## `Renesans\Security\ClientIpRateLimitKeyResolver`

**final readonly class** · namespace `Renesans\Security`

- Реализует: `Renesans\RateLimit\RateLimitKeyResolverInterface`

**Methods**

- `public function __construct(?Renesans\Security\ClientIpResolver $clientIpResolver = null)`
- `public function resolve(Psr\Http\Message\ServerRequestInterface $request): string`

## `Renesans\Security\ClientIpResolver`

**final class** · namespace `Renesans\Security`

**Cases / Constants**

- `public const string UNKNOWN = 'unknown'`

**Methods**

- `public function __construct(Renesans\Security\TrustedProxies|array $trustedProxies = [])`
- `public function clientIp(Psr\Http\Message\ServerRequestInterface $request): string`
- `public function host(Psr\Http\Message\ServerRequestInterface $request): string`
- `public function isSecure(Psr\Http\Message\ServerRequestInterface $request): bool`
- `public function isTrustedProxy(Psr\Http\Message\ServerRequestInterface $request): bool`
- `public function port(Psr\Http\Message\ServerRequestInterface $request): int`
- `public function remoteAddress(Psr\Http\Message\ServerRequestInterface $request): ?string`
- `public function scheme(Psr\Http\Message\ServerRequestInterface $request): string`
- `public function trustedProxies(): Renesans\Security\TrustedProxies`

## `Renesans\Security\ContentSecurityPolicy`

**final class** · namespace `Renesans\Security`

- Реализует: `Stringable`

**Methods**

- `public function __construct(array $directives = [], bool $reportOnly = false, ?string $nonce = null)`
- `public function __toString(): string`
- `public function addDirectiveValue(string $name, string $value): Renesans\Security\ContentSecurityPolicy`
- `public function addHash(string $name, string $algorithm, string $hash): Renesans\Security\ContentSecurityPolicy`
- `public function addNonce(string $directive): string`
- `public function directive(string $name, array|string $values = []): Renesans\Security\ContentSecurityPolicy`
- `public static function fromString(string $header, bool $reportOnly = false): Renesans\Security\ContentSecurityPolicy`
- `public function getDirective(string $name): ?array`
- `public function getDirectives(): array`
- `public function getNonce(): ?string`
- `public function hasDirective(string $name): bool`
- `public static function hashValue(string $algorithm, string $hash): string`
- `public function headerName(): string`
- `public function isReportOnly(): bool`
- `public static function nonceValue(string $nonce): string`
- `public function removeDirective(string $name): Renesans\Security\ContentSecurityPolicy`
- `public function reportOnly(bool $enabled = true): Renesans\Security\ContentSecurityPolicy`
- `public function toString(): string`
- `public function withDirective(string $name, array|string $values = []): Renesans\Security\ContentSecurityPolicy`
- `public function withNonce(string $nonce, array|string $directives = []): Renesans\Security\ContentSecurityPolicy`
- `public function withoutDirective(string $name): Renesans\Security\ContentSecurityPolicy`

## `Renesans\Security\CrossOriginEmbedderPolicy`

**final enum** · namespace `Renesans\Security`

- Реализует: `BackedEnum`, `UnitEnum`

**Properties**

- `public readonly string $name`
- `public readonly string $value`

**Methods**

- `public static function cases(): array`
- `public static function from(string|int $value): static`
- `public static function normalize(Renesans\Security\CrossOriginEmbedderPolicy|string $value): Renesans\Security\CrossOriginEmbedderPolicy`
- `public static function tryFrom(string|int $value): ?static`

## `Renesans\Security\CrossOriginOpenerPolicy`

**final enum** · namespace `Renesans\Security`

- Реализует: `BackedEnum`, `UnitEnum`

**Properties**

- `public readonly string $name`
- `public readonly string $value`

**Methods**

- `public static function cases(): array`
- `public static function from(string|int $value): static`
- `public static function normalize(Renesans\Security\CrossOriginOpenerPolicy|string $value): Renesans\Security\CrossOriginOpenerPolicy`
- `public static function tryFrom(string|int $value): ?static`

## `Renesans\Security\CrossOriginResourcePolicy`

**final enum** · namespace `Renesans\Security`

- Реализует: `BackedEnum`, `UnitEnum`

**Properties**

- `public readonly string $name`
- `public readonly string $value`

**Methods**

- `public static function cases(): array`
- `public static function from(string|int $value): static`
- `public static function normalize(Renesans\Security\CrossOriginResourcePolicy|string $value): Renesans\Security\CrossOriginResourcePolicy`
- `public static function tryFrom(string|int $value): ?static`

## `Renesans\Security\CspBuilder`

**final class** · namespace `Renesans\Security`

**Methods**

- `public static function default(): Renesans\Security\ContentSecurityPolicy`
- `public static function strict(): Renesans\Security\ContentSecurityPolicy`

## `Renesans\Security\CspNonce`

**final readonly class** · namespace `Renesans\Security`

- Реализует: `Stringable`

**Properties**

- `public readonly string $value`

**Methods**

- `public function __construct(string $value)`
- `public function __toString(): string`
- `public static function generate(): Renesans\Security\CspNonce`
- `public function headerValue(): string`

## `Renesans\Security\ForwardedElement`

**final readonly class** · namespace `Renesans\Security`

**Properties**

- `public readonly ?string $by`
- `public readonly ?string $for`
- `public readonly ?string $host`
- `public readonly ?string $proto`

**Methods**

- `public function __construct(?string $for = null, ?string $by = null, ?string $proto = null, ?string $host = null)`
- `public function byIp(): ?string`
- `public function byPort(): ?int`
- `public function forIp(): ?string`
- `public function forPort(): ?int`

## `Renesans\Security\ForwardedHeader`

**final class** · namespace `Renesans\Security`

**Methods**

- `public static function parse(string $header): array`
- `public static function tryParse(string $header): ?array`

## `Renesans\Security\ForwardedHeaderException`

**class** · namespace `Renesans\Security`

- Наследует: `Renesans\Security\SecurityException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Security\FrameOption`

**final enum** · namespace `Renesans\Security`

- Реализует: `BackedEnum`, `UnitEnum`

**Properties**

- `public readonly string $name`
- `public readonly string $value`

**Methods**

- `public static function cases(): array`
- `public static function from(string|int $value): static`
- `public static function normalize(Renesans\Security\FrameOption|string $value): Renesans\Security\FrameOption`
- `public static function tryFrom(string|int $value): ?static`

## `Renesans\Security\InvalidProxyException`

**class** · namespace `Renesans\Security`

- Наследует: `Renesans\Security\SecurityException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Security\InvalidSecurityHeaderException`

**class** · namespace `Renesans\Security`

- Наследует: `Renesans\Security\SecurityException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Security\PermissionsPolicy`

**final class** · namespace `Renesans\Security`

- Реализует: `Stringable`

**Methods**

- `public function __construct(array $features = [])`
- `public function __toString(): string`
- `public function allowAll(string $feature): Renesans\Security\PermissionsPolicy`
- `public function allowSelf(string $feature): Renesans\Security\PermissionsPolicy`
- `public function disable(string $feature): Renesans\Security\PermissionsPolicy`
- `public function feature(string $feature, array|string $allowlist = []): Renesans\Security\PermissionsPolicy`
- `public static function fromString(string $header): Renesans\Security\PermissionsPolicy`
- `public function getFeatures(): array`
- `public function hasFeature(string $feature): bool`
- `public function isEmpty(): bool`
- `public function toString(): string`

## `Renesans\Security\ReferrerPolicy`

**final enum** · namespace `Renesans\Security`

- Реализует: `BackedEnum`, `UnitEnum`

**Properties**

- `public readonly string $name`
- `public readonly string $value`

**Methods**

- `public static function cases(): array`
- `public static function from(string|int $value): static`
- `public static function normalize(Renesans\Security\ReferrerPolicy|string $value): Renesans\Security\ReferrerPolicy`
- `public static function tryFrom(string|int $value): ?static`

## `Renesans\Security\RemoteAddress`

**final readonly class** · namespace `Renesans\Security`

- Реализует: `Stringable`

**Properties**

- `public readonly ?string $ip`

**Methods**

- `public function __construct(?string $value)`
- `public function __toString(): string`
- `public static function fromServerParams(array $serverParams): Renesans\Security\RemoteAddress`
- `public static function fromString(?string $value): Renesans\Security\RemoteAddress`
- `public function isValid(): bool`
- `public function value(string $unknown = 'unknown'): string`

## `Renesans\Security\SecurityException`

**class** · namespace `Renesans\Security`

- Наследует: `RuntimeException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Security\SecurityHeadersMiddleware`

**final class** · namespace `Renesans\Security`

- Реализует: `Psr\Http\Server\MiddlewareInterface`

**Methods**

- `public function __construct(?Renesans\Security\SecurityHeadersOptions $options = null, ?Renesans\Security\ClientIpResolver $clientIpResolver = null)`
- `public static function nonceFromRequest(Psr\Http\Message\ServerRequestInterface $request): ?string`
- `public function process(Psr\Http\Message\ServerRequestInterface $request, Psr\Http\Server\RequestHandlerInterface $handler): Psr\Http\Message\ResponseInterface`

## `Renesans\Security\SecurityHeadersOptions`

**final readonly class** · namespace `Renesans\Security`

**Properties**

- `public readonly Renesans\Security\ContentSecurityPolicy|string|null $csp`
- `public readonly Renesans\Security\CrossOriginEmbedderPolicy|string|null $crossOriginEmbedderPolicy`
- `public readonly Renesans\Security\CrossOriginOpenerPolicy|string|null $crossOriginOpenerPolicy`
- `public readonly Renesans\Security\CrossOriginResourcePolicy|string|null $crossOriginResourcePolicy`
- `public readonly Renesans\Security\FrameOption|string|null $frameOptions`
- `public readonly Renesans\Security\PermissionsPolicy|string|null $permissionsPolicy`
- `public readonly Renesans\Security\ReferrerPolicy|string|null $referrerPolicy`
- `public readonly Renesans\Security\XssProtection|string|false|null $xssProtection`
- `public readonly array $cspNonceDirectives`
- `public readonly array $customHeaders`
- `public readonly bool $hsts`
- `public readonly bool $hstsAlways`
- `public readonly bool $hstsIncludeSubDomains`
- `public readonly bool $hstsPreload`
- `public readonly bool $overrideExisting`
- `public readonly bool $removePoweredBy`
- `public readonly bool $removeServerHeader`
- `public readonly bool $xContentTypeOptions`
- `public readonly int $hstsMaxAge`

**Methods**

- `public function __construct(Renesans\Security\ContentSecurityPolicy|string|null $csp = null, bool $hsts = true, int $hstsMaxAge = 31536000, bool $hstsIncludeSubDomains = true, bool $hstsPreload = false, bool $hstsAlways = false, bool $xContentTypeOptions = true, Renesans\Security\FrameOption|string|null $frameOptions = Renesans\Security\FrameOption::Deny, Renesans\Security\ReferrerPolicy|string|null $referrerPolicy = Renesans\Security\ReferrerPolicy::StrictOriginWhenCrossOrigin, Renesans\Security\PermissionsPolicy|string|null $permissionsPolicy = null, Renesans\Security\CrossOriginOpenerPolicy|string|null $crossOriginOpenerPolicy = Renesans\Security\CrossOriginOpenerPolicy::SameOrigin, Renesans\Security\CrossOriginEmbedderPolicy|string|null $crossOriginEmbedderPolicy = null, Renesans\Security\CrossOriginResourcePolicy|string|null $crossOriginResourcePolicy = Renesans\Security\CrossOriginResourcePolicy::SameOrigin, Renesans\Security\XssProtection|string|false|null $xssProtection = Renesans\Security\XssProtection::Disabled, bool $removeServerHeader = true, bool $removePoweredBy = true, array $customHeaders = [], array $cspNonceDirectives = [], bool $overrideExisting = false)`

## `Renesans\Security\SecurityServiceProvider`

**final class** · namespace `Renesans\Security`

- Реализует: `Renesans\Application\ServiceProviderInterface`

**Methods**

- `public function boot(Renesans\Application\Application $app): void`
- `public function register(Renesans\Application\Application $app): void`

## `Renesans\Security\TrustedProxies`

**final class** · namespace `Renesans\Security`

**Methods**

- `public function __construct(array $proxies = [], array $excluded = [])`
- `public function all(): array`
- `public function excluded(): array`
- `public function isEmpty(): bool`
- `public function isTrusted(string $ip): bool`

## `Renesans\Security\TrustedProxy`

**final readonly class** · namespace `Renesans\Security`

- Реализует: `Stringable`

**Properties**

- `public readonly bool $isCidr`
- `public readonly int $family`
- `public readonly int $prefixLength`
- `public readonly string $address`

**Methods**

- `public function __construct(string $address, int $prefixLength, int $family, bool $isCidr, string $binary)`
- `public function __toString(): string`
- `public function contains(string $ip): bool`
- `public function containsBinary(string $binary): bool`
- `public static function fromString(string $cidr): Renesans\Security\TrustedProxy`

## `Renesans\Security\XssProtection`

**final enum** · namespace `Renesans\Security`

- Реализует: `BackedEnum`, `UnitEnum`

**Properties**

- `public readonly string $name`
- `public readonly string $value`

**Methods**

- `public static function cases(): array`
- `public static function from(string|int $value): static`
- `public static function normalize(Renesans\Security\XssProtection|string $value): Renesans\Security\XssProtection`
- `public static function tryFrom(string|int $value): ?static`

