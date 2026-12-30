# Пакет `renesans/rate-limit`

> Сгенерировано `scripts/generate-api-reference.php`. Не редактируйте вручную.

[← API Reference](index.md)

Namespace: `Renesans\RateLimit`. Публичных типов: 18.

## `Renesans\RateLimit\CallableKeyResolver`

**final class** · namespace `Renesans\RateLimit`

- Реализует: `Renesans\RateLimit\RateLimitKeyResolverInterface`

**Methods**

- `public function __construct(callable $resolver)`
- `public function resolve(Psr\Http\Message\ServerRequestInterface $request): string`

## `Renesans\RateLimit\ClientIpKeyResolver`

**final class** · namespace `Renesans\RateLimit`

- Реализует: `Renesans\RateLimit\RateLimitKeyResolverInterface`

**Methods**

- `public function __construct(array $trustedProxies = [], string $headerMode = Renesans\Security\ClientIpResolver::HEADER_STRICT)`
- `public function resolve(Psr\Http\Message\ServerRequestInterface $request): string`

## `Renesans\RateLimit\ClientIpRateLimitKeyResolver`

**final readonly class** · namespace `Renesans\RateLimit`

- Реализует: `Renesans\RateLimit\RateLimitKeyResolverInterface`

**Methods**

- `public function __construct(?Renesans\Security\ClientIpResolver $clientIpResolver = null)`
- `public function resolve(Psr\Http\Message\ServerRequestInterface $request): string`

## `Renesans\RateLimit\InMemoryRateLimitStore`

**final class** · namespace `Renesans\RateLimit`

- Реализует: `Renesans\RateLimit\RateLimitStoreInterface`

**Methods**

- `public function __construct(?Closure $clock = null, int $maxKeys = 10000)`
- `public function attempt(Renesans\RateLimit\RateLimitRule $rule, string $key, ?int $now = null): Renesans\RateLimit\RateLimitResult`
- `public function clear(string $key): void`
- `public function peek(Renesans\RateLimit\RateLimitRule $rule, string $key, ?int $now = null): Renesans\RateLimit\RateLimitResult`

## `Renesans\RateLimit\InvalidRateLimitException`

**final class** · namespace `Renesans\RateLimit`

- Наследует: `InvalidArgumentException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\RateLimit\RateLimitAlgorithm`

**final enum** · namespace `Renesans\RateLimit`

- Реализует: `BackedEnum`, `UnitEnum`

**Properties**

- `public readonly string $name`
- `public readonly string $value`

**Methods**

- `public static function cases(): array`
- `public static function from(string|int $value): static`
- `public static function tryFrom(string|int $value): ?static`

## `Renesans\RateLimit\RateLimitException`

**class** · namespace `Renesans\RateLimit`

- Наследует: `RuntimeException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\RateLimit\RateLimitHeaders`

**final class** · namespace `Renesans\RateLimit`

**Methods**

- `public static function apply(Psr\Http\Message\ResponseInterface $response, array $headers): Psr\Http\Message\ResponseInterface`
- `public static function build(Renesans\RateLimit\RateLimitResult $result, bool $includeLegacy = false): array`

## `Renesans\RateLimit\RateLimitKeyResolverInterface`

**interface** · namespace `Renesans\RateLimit`

**Methods**

- `public function resolve(Psr\Http\Message\ServerRequestInterface $request): string`

## `Renesans\RateLimit\RateLimitMiddleware`

**final class** · namespace `Renesans\RateLimit`

- Реализует: `Psr\Http\Server\MiddlewareInterface`

**Methods**

- `public function __construct(Renesans\RateLimit\RateLimiter $limiter, Renesans\RateLimit\RateLimitRule|callable|array $rule, Renesans\RateLimit\RateLimitKeyResolverInterface|callable|null $keyResolver = null, ?callable $onExceeded = null, ?Renesans\RateLimit\RateLimitMiddlewareOptions $options = null)`
- `public function process(Psr\Http\Message\ServerRequestInterface $request, Psr\Http\Server\RequestHandlerInterface $handler): Psr\Http\Message\ResponseInterface`

## `Renesans\RateLimit\RateLimitMiddlewareOptions`

**final readonly class** · namespace `Renesans\RateLimit`

**Properties**

- `public readonly bool $includeLegacyHeaders`
- `public readonly bool $skipOptions`
- `public readonly string $keyPrefix`

**Methods**

- `public function __construct(bool $includeLegacyHeaders = false, bool $skipOptions = false, string $keyPrefix = 'rate_limit:', ?callable $onExceeded = null)`
- `public function onExceeded(): ?Closure`

## `Renesans\RateLimit\RateLimitResult`

**final readonly class** · namespace `Renesans\RateLimit`

**Properties**

- `public readonly Renesans\RateLimit\RateLimitAlgorithm $algorithm`
- `public readonly bool $allowed`
- `public readonly int $limit`
- `public readonly int $remaining`
- `public readonly int $resetAt`
- `public readonly int $retryAfter`
- `public readonly int $used`
- `public readonly string $key`

**Methods**

- `public function __construct(bool $allowed, int $limit, int $remaining, int $resetAt, int $retryAfter, int $used, Renesans\RateLimit\RateLimitAlgorithm $algorithm, string $key)`
- `public function headers(bool $includeLegacy = false): array`
- `public function isAllowed(): bool`
- `public function isLimited(): bool`

## `Renesans\RateLimit\RateLimitRule`

**final readonly class** · namespace `Renesans\RateLimit`

**Properties**

- `public readonly Renesans\RateLimit\RateLimitAlgorithm $algorithm`
- `public readonly int $cost`
- `public readonly int $decaySeconds`
- `public readonly int $maxAttempts`
- `public readonly string $key`

**Methods**

- `public function __construct(string $key, int $maxAttempts, int $decaySeconds, Renesans\RateLimit\RateLimitAlgorithm $algorithm = Renesans\RateLimit\RateLimitAlgorithm::FixedWindow, int $cost = 1)`
- `public function bucketKey(string $subject): string`

## `Renesans\RateLimit\RateLimitStoreException`

**final class** · namespace `Renesans\RateLimit`

- Наследует: `Renesans\RateLimit\RateLimitException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\RateLimit\RateLimitStoreInterface`

**interface** · namespace `Renesans\RateLimit`

**Methods**

- `public function attempt(Renesans\RateLimit\RateLimitRule $rule, string $key, ?int $now = null): Renesans\RateLimit\RateLimitResult`
- `public function clear(string $key): void`
- `public function peek(Renesans\RateLimit\RateLimitRule $rule, string $key, ?int $now = null): Renesans\RateLimit\RateLimitResult`

## `Renesans\RateLimit\RateLimiter`

**final class** · namespace `Renesans\RateLimit`

**Methods**

- `public function __construct(Renesans\RateLimit\RateLimitStoreInterface $store, ?Closure $clock = null)`
- `public function attempt(string $key, int $maxAttempts, int $decaySeconds, Renesans\RateLimit\RateLimitAlgorithm $algorithm = Renesans\RateLimit\RateLimitAlgorithm::FixedWindow, int $cost = 1): Renesans\RateLimit\RateLimitResult`
- `public function attemptRule(Renesans\RateLimit\RateLimitRule $rule, string $key): Renesans\RateLimit\RateLimitResult`
- `public function check(string $key, int $maxAttempts, int $decaySeconds, Renesans\RateLimit\RateLimitAlgorithm $algorithm = Renesans\RateLimit\RateLimitAlgorithm::FixedWindow, int $cost = 1): Renesans\RateLimit\RateLimitResult`
- `public function checkRule(Renesans\RateLimit\RateLimitRule $rule, string $key): Renesans\RateLimit\RateLimitResult`
- `public function clear(string $key): void`
- `public function getStore(): Renesans\RateLimit\RateLimitStoreInterface`
- `public function peek(string $key, int $maxAttempts, int $decaySeconds, Renesans\RateLimit\RateLimitAlgorithm $algorithm = Renesans\RateLimit\RateLimitAlgorithm::FixedWindow, int $cost = 1): Renesans\RateLimit\RateLimitResult`
- `public function remaining(string $key, int $maxAttempts, int $decaySeconds, Renesans\RateLimit\RateLimitAlgorithm $algorithm = Renesans\RateLimit\RateLimitAlgorithm::FixedWindow, int $cost = 1): int`
- `public function reset(string $key): void`

## `Renesans\RateLimit\RedisRateLimitStore`

**final class** · namespace `Renesans\RateLimit`

- Реализует: `Renesans\RateLimit\RateLimitStoreInterface`

**Methods**

- `public function __construct(Renesans\Redis\RedisClient $client, string $keyPrefix = 'renesans:rate_limit:')`
- `public function attempt(Renesans\RateLimit\RateLimitRule $rule, string $key, ?int $now = null): Renesans\RateLimit\RateLimitResult`
- `public function clear(string $key): void`
- `public function keyPrefix(): string`
- `public function peek(Renesans\RateLimit\RateLimitRule $rule, string $key, ?int $now = null): Renesans\RateLimit\RateLimitResult`

## `Renesans\RateLimit\UserOrIpKeyResolver`

**final class** · namespace `Renesans\RateLimit`

- Реализует: `Renesans\RateLimit\RateLimitKeyResolverInterface`

**Methods**

- `public function __construct(?callable $userIdResolver = null, ?Renesans\RateLimit\RateLimitKeyResolverInterface $fallback = null)`
- `public function resolve(Psr\Http\Message\ServerRequestInterface $request): string`

