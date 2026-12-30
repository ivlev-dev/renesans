# Пакет `renesans/session`

> Сгенерировано `scripts/generate-api-reference.php`. Не редактируйте вручную.

[← API Reference](index.md)

Namespace: `Renesans\Session`. Публичных типов: 16.

## `Renesans\Session\FileSessionStore`

**final class** · namespace `Renesans\Session`

- Реализует: `Renesans\Session\SessionStoreClockInterface`, `Renesans\Session\SessionStoreInterface`, `Renesans\Session\SessionStoreLockInterface`, `Renesans\Session\SessionStoreTouchInterface`, `Renesans\Session\SessionStoreUserInterface`

**Methods**

- `public function __construct(string $directory, ?Closure $clock = null)`
- `public function acquireLock(string $id, string $token, int $ttlSeconds): bool`
- `public function destroy(string $id): void`
- `public function destroyForUser(string $userId, string $sessionKey = 'auth.user_id'): int`
- `public function gc(int $maxLifetimeSeconds): int`
- `public function read(string $id): ?array`
- `public function releaseLock(string $id, string $token): void`
- `public function touch(string $id, int $ttlSeconds, ?int $lastActivityAt = null): bool`
- `public function touchAt(string $id, int $ttlSeconds, ?int $lastActivityAt, int $now): bool`
- `public function write(string $id, array $data, int $ttlSeconds): void`
- `public function writeAt(string $id, array $data, int $ttlSeconds, int $now): void`

## `Renesans\Session\InMemorySessionStore`

**final class** · namespace `Renesans\Session`

- Реализует: `Renesans\Session\SessionStoreClockInterface`, `Renesans\Session\SessionStoreInterface`, `Renesans\Session\SessionStoreLockInterface`, `Renesans\Session\SessionStoreTouchInterface`, `Renesans\Session\SessionStoreUserInterface`

**Methods**

- `public function __construct(?Closure $clock = null)`
- `public function acquireLock(string $id, string $token, int $ttlSeconds): bool`
- `public function clear(): void`
- `public function count(): int`
- `public function destroy(string $id): void`
- `public function destroyForUser(string $userId, string $sessionKey = 'auth.user_id'): int`
- `public function gc(int $maxLifetimeSeconds): int`
- `public function read(string $id): ?array`
- `public function releaseLock(string $id, string $token): void`
- `public function touch(string $id, int $ttlSeconds, ?int $lastActivityAt = null): bool`
- `public function touchAt(string $id, int $ttlSeconds, ?int $lastActivityAt, int $now): bool`
- `public function write(string $id, array $data, int $ttlSeconds): void`
- `public function writeAt(string $id, array $data, int $ttlSeconds, int $now): void`

## `Renesans\Session\InvalidSessionException`

**class** · namespace `Renesans\Session`

- Наследует: `Renesans\Session\SessionException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Session\RedisSessionStore`

**final class** · namespace `Renesans\Session`

- Реализует: `Renesans\Session\SessionStoreClockInterface`, `Renesans\Session\SessionStoreInterface`, `Renesans\Session\SessionStoreLockInterface`, `Renesans\Session\SessionStoreTouchInterface`, `Renesans\Session\SessionStoreUserInterface`

**Methods**

- `public function __construct(Renesans\Redis\RedisClient $redis, string $prefix = 'renesans:session:', ?Closure $clock = null)`
- `public function acquireLock(string $id, string $token, int $ttlSeconds): bool`
- `public function destroy(string $id): void`
- `public function destroyForUser(string $userId, string $sessionKey = 'auth.user_id'): int`
- `public function gc(int $maxLifetimeSeconds): int`
- `public function read(string $id): ?array`
- `public function releaseLock(string $id, string $token): void`
- `public function touch(string $id, int $ttlSeconds, ?int $lastActivityAt = null): bool`
- `public function touchAt(string $id, int $ttlSeconds, ?int $lastActivityAt, int $now): bool`
- `public function write(string $id, array $data, int $ttlSeconds): void`
- `public function writeAt(string $id, array $data, int $ttlSeconds, int $now): void`

## `Renesans\Session\Session`

**final class** · namespace `Renesans\Session`

**Methods**

- `public function __construct(string $id, array $data = [], ?int $createdAt = null, ?int $lastActivityAt = null, array $flash = [], ?string $csrfToken = null, bool $isNew = true, ?Closure $clock = null, int $idBytes = 32)`
- `public function __destruct()`
- `public function ageFlash(): void`
- `public function all(): array`
- `public function allFlash(): array`
- `public function clear(): void`
- `public function csrfToken(): string`
- `public function destroy(): void`
- `public function flash(string $key, mixed $value): void`
- `public static function fromStorage(string $id, array $payload, Closure $clock, int $idBytes = 32): Renesans\Session\Session`
- `public function get(string $key, mixed $default = null): mixed`
- `public function getCreatedAt(): int`
- `public function getCsrfToken(): string`
- `public function getFlash(string $key, mixed $default = null): mixed`
- `public function getLastActivityAt(): int`
- `public function has(string $key): bool`
- `public function hasFlash(string $key): bool`
- `public function id(): string`
- `public function invalidate(): void`
- `public function isDestroyed(): bool`
- `public function isDirty(): bool`
- `public function isNew(): bool`
- `public function isPersistedDestroyed(): bool`
- `public function isRegenerated(): bool`
- `public function keep(?string $key = null): void`
- `public function markPersisted(int $now): void`
- `public function pendingDestroyIds(): array`
- `public function pull(string $key, mixed $default = null): mixed`
- `public function push(string $key, mixed $value): void`
- `public function reflash(?string $key = null): void`
- `public function regenerate(bool $destroyOld = true): void`
- `public function regenerateCsrfToken(): string`
- `public function remove(string $key): void`
- `public function requiresCookie(): bool`
- `public function set(string $key, mixed $value): void`
- `public function toStorage(): array`
- `public function touch(?int $now = null): void`
- `public function touchActivity(?int $now = null): void`
- `public function validateCsrfToken(?string $token): bool`

## `Renesans\Session\SessionCodec`

**final class** · namespace `Renesans\Session`

**Cases / Constants**

- `public const int ENVELOPE_HEADER_LENGTH = 46`

**Methods**

- `public static function assertSerializable(mixed $value, int $depth = 0): void`
- `public static function buildEnvelopeHeader(int $expiresAt, bool $hasLastActivity, int $lastActivityAt): string`
- `public static function decode(string $encoded): ?array`
- `public static function decodeEnvelope(string $encoded): ?array`
- `public static function encode(array $data): string`
- `public static function encodeEnvelope(array $data, int $expiresAt): string`
- `public static function parseEnvelopeHeader(string $header): ?array`
- `public static function updateEnvelopeHeader(string $header, int $expiresAt, ?int $lastActivityAt): ?string`

## `Renesans\Session\SessionException`

**class** · namespace `Renesans\Session`

- Наследует: `RuntimeException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Session\SessionManager`

**final class** · namespace `Renesans\Session`

**Methods**

- `public function __construct(Renesans\Session\SessionStoreInterface $store, Renesans\Session\SessionOptions $options = new \Renesans\Session\SessionOptions(...), ?Closure $clock = null)`
- `public function destroy(Renesans\Session\Session $session): ?Renesans\Cookie\Cookie`
- `public function destroyForUser(string $userId, string $sessionKey = 'auth.user_id'): int`
- `public function gc(bool $force = false): int`
- `public function getOptions(): Renesans\Session\SessionOptions`
- `public function getStore(): Renesans\Session\SessionStoreInterface`
- `public function invalidate(Renesans\Session\Session $session): ?Renesans\Cookie\Cookie`
- `public function now(): int`
- `public function release(Renesans\Session\Session $session): void`
- `public function save(Renesans\Session\Session $session): ?Renesans\Cookie\Cookie`
- `public function start(Psr\Http\Message\ServerRequestInterface $request): Renesans\Session\Session`
- `public function supportsUserRevocation(): bool`

## `Renesans\Session\SessionMiddleware`

**final class** · namespace `Renesans\Session`

- Реализует: `Psr\Http\Server\MiddlewareInterface`

**Methods**

- `public function __construct(Renesans\Session\SessionManager $manager)`
- `public function process(Psr\Http\Message\ServerRequestInterface $request, Psr\Http\Server\RequestHandlerInterface $handler): Psr\Http\Message\ResponseInterface`
- `public static function sessionFromRequest(Psr\Http\Message\ServerRequestInterface $request): ?Renesans\Session\Session`

## `Renesans\Session\SessionOptions`

**final readonly class** · namespace `Renesans\Session`

**Properties**

- `public readonly ?Renesans\Cookie\CookieSigner $signer`
- `public readonly ?string $domain`
- `public readonly Renesans\Cookie\SameSite $sameSite`
- `public readonly bool $httpOnly`
- `public readonly bool $partitioned`
- `public readonly bool $secure`
- `public readonly int $absoluteTimeout`
- `public readonly int $cookieLifetime`
- `public readonly int $gcProbability`
- `public readonly int $idBytes`
- `public readonly int $idleTimeout`
- `public readonly string $cookieName`
- `public readonly string $path`

**Methods**

- `public function __construct(string $cookieName = 'renesans_session', int $cookieLifetime = 0, int $idleTimeout = 1800, int $absoluteTimeout = 86400, bool $secure = true, bool $httpOnly = true, Renesans\Cookie\SameSite $sameSite = Renesans\Cookie\SameSite::Lax, string $path = '/', ?string $domain = null, bool $partitioned = false, ?Renesans\Cookie\CookieSigner $signer = null, int $gcProbability = 2, int $idBytes = 32)`
- `public static function default(): Renesans\Session\SessionOptions`

## `Renesans\Session\SessionStoreClockInterface`

**interface** · namespace `Renesans\Session`

Optional store capability that lets SessionManager reuse the request timestamp instead of querying the clock a second time during write/touch.

**Methods**

- `public function touchAt(string $id, int $ttlSeconds, ?int $lastActivityAt, int $now): bool`
- `public function writeAt(string $id, array $data, int $ttlSeconds, int $now): void`

## `Renesans\Session\SessionStoreException`

**class** · namespace `Renesans\Session`

- Наследует: `Renesans\Session\SessionException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Session\SessionStoreInterface`

**interface** · namespace `Renesans\Session`

**Methods**

- `public function destroy(string $id): void`
- `public function gc(int $maxLifetimeSeconds): int`
- `public function read(string $id): ?array`
- `public function write(string $id, array $data, int $ttlSeconds): void`

## `Renesans\Session\SessionStoreLockInterface`

**interface** · namespace `Renesans\Session`

**Methods**

- `public function acquireLock(string $id, string $token, int $ttlSeconds): bool`
- `public function releaseLock(string $id, string $token): void`

## `Renesans\Session\SessionStoreTouchInterface`

**interface** · namespace `Renesans\Session`

Optional store capability: refresh session TTL and activity metadata without rewriting the serialized session payload. Implementations are responsible for enforcing the refreshed TTL on read().

**Methods**

- `public function touch(string $id, int $ttlSeconds, ?int $lastActivityAt = null): bool` — Extend the session TTL and update activity metadata if the session exists.

## `Renesans\Session\SessionStoreUserInterface`

**interface** · namespace `Renesans\Session`

**Methods**

- `public function destroyForUser(string $userId, string $sessionKey = 'auth.user_id'): int`

