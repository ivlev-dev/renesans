# Пакет `renesans/auth`

> Сгенерировано `scripts/generate-api-reference.php`. Не редактируйте вручную.

[← API Reference](index.md)

Namespace: `Renesans\Auth`. Публичных типов: 50.

## `Renesans\Auth\ApiToken`

**final readonly class** · namespace `Renesans\Auth`

**Properties**

- `public readonly ?int $expiresAt`
- `public readonly ?int $lastUsedAt`
- `public readonly ?int $revokedAt`
- `public readonly array $metadata`
- `public readonly array $permissions`
- `public readonly int $createdAt`
- `public readonly string $fingerprint`
- `public readonly string $id`
- `public readonly string $name`
- `public readonly string $tokenHash`
- `public readonly string $userId`

**Methods**

- `public function __construct(string $id, string $name, string $userId, array $permissions = [], ?int $expiresAt = null, ?int $lastUsedAt = null, ?int $revokedAt = null, int $createdAt = 0, array $metadata = [], string $tokenHash = '', string $fingerprint = '')`
- `public function hasPermission(string $permission): bool`
- `public function isActive(int $now): bool`
- `public function isExpired(int $now): bool`
- `public function isRevoked(): bool`
- `public function restrictsPermissions(): bool`
- `public function withDetails(?string $name = null, ?array $permissions = null, ?int $expiresAt = null, ?array $metadata = null): Renesans\Auth\ApiToken`
- `public function withLastUsedAt(int $lastUsedAt): Renesans\Auth\ApiToken`
- `public function withRevokedAt(int $revokedAt): Renesans\Auth\ApiToken`

## `Renesans\Auth\ApiTokenAuthenticationResult`

**final readonly class** · namespace `Renesans\Auth`

**Properties**

- `public readonly Renesans\Auth\ApiToken $token`
- `public readonly Renesans\Auth\Contracts\UserInterface $user`

**Methods**

- `public function __construct(Renesans\Auth\Contracts\UserInterface $user, Renesans\Auth\ApiToken $token)`
- `public function permissions(): array`
- `public function userId(): string`

## `Renesans\Auth\ApiTokenException`

**final class** · namespace `Renesans\Auth`

- Наследует: `Renesans\Auth\Contracts\AuthException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Auth\ApiTokenGuard`

**final class** · namespace `Renesans\Auth`

- Реализует: `Renesans\Auth\GuardInterface`

**Methods**

- `public function __construct(Renesans\Auth\ApiTokenManager $manager, Renesans\Auth\UserProviderInterface $provider, bool $allowBearer = true, bool $allowApiKey = true, string $apiKeyHeader = 'X-API-Key')`
- `public function authenticate(Psr\Http\Message\ServerRequestInterface $request): ?Renesans\Auth\Contracts\UserInterface`
- `public function authenticateResult(Psr\Http\Message\ServerRequestInterface $request): ?Renesans\Auth\ApiTokenAuthenticationResult`
- `public function authenticateToken(string $plainToken, ?int $now = null): ?Renesans\Auth\Contracts\UserInterface`
- `public function authenticateTokenResult(string $plainToken, ?int $now = null): ?Renesans\Auth\ApiTokenAuthenticationResult`
- `public function hasToken(Psr\Http\Message\ServerRequestInterface $request): bool`
- `public function issueToken(string $userId, string $name, ?array $permissions = null, ?int $expiresAt = null, array $metadata = []): Renesans\Auth\IssuedApiToken`
- `public function login(Psr\Http\Message\ServerRequestInterface $request, Renesans\Auth\Contracts\UserInterface $user): void`
- `public function logout(Psr\Http\Message\ServerRequestInterface $request): void`
- `public function tokensFromRequest(Psr\Http\Message\ServerRequestInterface $request): array`

## `Renesans\Auth\ApiTokenManager`

**final class** · namespace `Renesans\Auth`

**Methods**

- `public function __construct(Renesans\Auth\ApiTokenStoreInterface $store, Renesans\Auth\ApiTokenOptions $options = new \Renesans\Auth\ApiTokenOptions(...), ?Closure $clock = null, Renesans\Auth\Audit\AuditLogInterface|Renesans\Auth\Audit\AuditTrail|null $audit = null)`
- `public function find(string $plainToken, ?int $now = null): ?Renesans\Auth\ApiToken`
- `public function issue(string $userId, string $name, ?array $permissions = null, ?int $expiresAt = null, array $metadata = []): Renesans\Auth\IssuedApiToken`
- `public function listForUser(string $userId): array`
- `public function now(): int`
- `public function options(): Renesans\Auth\ApiTokenOptions`
- `public function revoke(string $id): ?Renesans\Auth\ApiToken`
- `public function revokeAllForUser(string $userId): int`
- `public function rotate(Renesans\Auth\ApiToken $token, ?string $name = null, ?array $permissions = null, ?int $expiresAt = null, ?array $metadata = null): Renesans\Auth\IssuedApiToken`
- `public function touch(string $id, ?int $now = null): void`
- `public function verify(string $plainToken, ?int $now = null): ?Renesans\Auth\ApiToken`

## `Renesans\Auth\ApiTokenOptions`

**final readonly class** · namespace `Renesans\Auth`

**Cases / Constants**

- `public const int DEFAULT_TTL = 2592000`

**Properties**

- `public readonly ?int $defaultTtl`
- `public readonly int $selectorBytes`
- `public readonly int $tokenBytes`
- `public readonly string $prefix`

**Methods**

- `public function __construct(string $prefix = 'rnsp_', ?int $defaultTtl = self::DEFAULT_TTL, int $selectorBytes = 16, int $tokenBytes = 32)`

## `Renesans\Auth\ApiTokenStoreInterface`

**interface** · namespace `Renesans\Auth`

**Methods**

- `public function findById(string $id): ?Renesans\Auth\ApiToken`
- `public function findBySelector(string $selector): ?Renesans\Auth\ApiToken`
- `public function gc(int $now): int`
- `public function listForUser(string $userId): array`
- `public function revoke(string $id, int $revokedAt): ?Renesans\Auth\ApiToken`
- `public function revokeAllForUser(string $userId, int $revokedAt): int`
- `public function save(Renesans\Auth\ApiToken $token): void`
- `public function touchLastUsed(string $id, int $lastUsedAt): void`

## `Renesans\Auth\AuthContext`

**final readonly class** · namespace `Renesans\Auth`

**Properties**

- `public readonly ?Renesans\Auth\Contracts\UserInterface $user`
- `public readonly ?array $apiTokenPermissions`
- `public readonly Renesans\Auth\Rbac\Gate $gate`
- `public readonly bool $viaRemember`
- `public readonly string $guard`

**Methods**

- `public function __construct(?Renesans\Auth\Contracts\UserInterface $user, string $guard, Renesans\Auth\Rbac\Gate $gate, bool $viaRemember = false, ?array $apiTokenPermissions = null)`
- `public function apiTokenPermissions(): ?array`
- `public function authorize(string $ability, mixed ...$arguments): void`
- `public function can(string $ability, mixed ...$arguments): bool`
- `public function cannot(string $ability, mixed ...$arguments): bool`
- `public function guard(): string`
- `public function hasPermission(string $permission): bool`
- `public function hasRole(string $role): bool`
- `public function id(): ?string`
- `public function isApiToken(): bool`
- `public function isAuthenticated(): bool`
- `public function user(): ?Renesans\Auth\Contracts\UserInterface`
- `public function viaRemember(): bool`

## `Renesans\Auth\AuthManager`

**final class** · namespace `Renesans\Auth`

**Methods**

- `public function __construct(Renesans\Auth\SessionGuard $sessionGuard, Renesans\Auth\PasswordAuthenticator $authenticator, ?Renesans\Auth\JwtGuard $jwtGuard = null, ?Renesans\Auth\RememberMeManager $rememberMe = null, ?Renesans\Auth\Rbac\Gate $gate = null, ?Renesans\Auth\ApiTokenGuard $apiTokenGuard = null, ?Renesans\Auth\GuardRegistry $guards = null, Renesans\Auth\Rbac\AccessControlRegistryInterface|Renesans\Auth\Rbac\AccessControl|null $accessControl = null, Renesans\Auth\Audit\AuditLogInterface|Renesans\Auth\Audit\AuditTrail|null $audit = null)`
- `public function accessControl(): ?Renesans\Auth\Rbac\AccessControl`
- `public function apiTokenGuard(): ?Renesans\Auth\ApiTokenGuard`
- `public function attempt(Psr\Http\Message\ServerRequestInterface $request, array $credentials, bool $remember = false): ?Renesans\Auth\Contracts\UserInterface`
- `public function auditTrail(): Renesans\Auth\Audit\AuditTrail`
- `public function authenticate(Psr\Http\Message\ServerRequestInterface $request, ?string $guard = null): Renesans\Auth\AuthContext`
- `public function authenticateChain(Psr\Http\Message\ServerRequestInterface $request, array $guardNames): Renesans\Auth\AuthContext`
- `public function authenticateUsing(Psr\Http\Message\ServerRequestInterface $request, string $guard): Renesans\Auth\AuthContext`
- `public function authorize(Psr\Http\Message\ServerRequestInterface $request, string $ability, mixed ...$arguments): void`
- `public function can(Psr\Http\Message\ServerRequestInterface $request, string $ability, mixed ...$arguments): bool`
- `public function check(Psr\Http\Message\ServerRequestInterface $request): bool`
- `public function context(Psr\Http\Message\ServerRequestInterface $request): Renesans\Auth\AuthContext`
- `public function gate(): Renesans\Auth\Rbac\Gate`
- `public function guard(string $name): Renesans\Auth\GuardInterface`
- `public function guards(): Renesans\Auth\GuardRegistry`
- `public function guest(Psr\Http\Message\ServerRequestInterface $request): bool`
- `public function id(Psr\Http\Message\ServerRequestInterface $request): ?string`
- `public function login(Psr\Http\Message\ServerRequestInterface $request, Renesans\Auth\Contracts\UserInterface $user, bool $remember = false, string $method = 'session'): void`
- `public function logout(Psr\Http\Message\ServerRequestInterface $request): void`
- `public function queueCookie(Psr\Http\Message\ServerRequestInterface $request, Renesans\Cookie\Cookie $cookie): void`
- `public function user(Psr\Http\Message\ServerRequestInterface $request): ?Renesans\Auth\Contracts\UserInterface`

## `Renesans\Auth\AuthMiddleware`

**final class** · namespace `Renesans\Auth`

- Реализует: `Psr\Http\Server\MiddlewareInterface`

**Methods**

- `public function __construct(Renesans\Auth\AuthManager $manager)`
- `public static function contextFromRequest(Psr\Http\Message\ServerRequestInterface $request): ?Renesans\Auth\AuthContext`
- `public function process(Psr\Http\Message\ServerRequestInterface $request, Psr\Http\Server\RequestHandlerInterface $handler): Psr\Http\Message\ResponseInterface`

## `Renesans\Auth\AuthenticationException`

**final class** · namespace `Renesans\Auth`

- Наследует: `Renesans\Auth\Contracts\AuthException`
- Реализует: `Stringable`, `Throwable`

**Methods**

- `public function __construct(string $message = 'Authentication failed.', int $code = 401, ?Throwable $previous = null)`

## `Renesans\Auth\EmailVerificationException`

**class** · namespace `Renesans\Auth`

- Наследует: `Renesans\Auth\Contracts\AuthException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Auth\EmailVerificationManager`

**final class** · namespace `Renesans\Auth`

**Methods**

- `public function __construct(Renesans\Auth\EmailVerificationStoreInterface $store, Renesans\Auth\UserProviderInterface $provider, Renesans\Auth\EmailVerificationOptions $options = new \Renesans\Auth\EmailVerificationOptions(...), ?Closure $clock = null, ?callable $onVerified = null, Renesans\Auth\Audit\AuditLogInterface|Renesans\Auth\Audit\AuditTrail|null $audit = null)`
- `public function gc(int $now): int`
- `public function now(): int`
- `public function options(): Renesans\Auth\EmailVerificationOptions`
- `public function request(string $userId, ?string $email = null): Renesans\Auth\EmailVerificationResult`
- `public function revokeForUser(string $userId): void`
- `public function validateToken(string $plainToken): ?string`
- `public function verify(string $plainToken, ?string $expectedEmail = null): ?Renesans\Auth\Contracts\UserInterface`

## `Renesans\Auth\EmailVerificationOptions`

**final readonly class** · namespace `Renesans\Auth`

**Properties**

- `public readonly int $tokenBytes`
- `public readonly int $ttl`

**Methods**

- `public function __construct(int $ttl = 86400, int $tokenBytes = 32)`

## `Renesans\Auth\EmailVerificationResult`

**final readonly class** · namespace `Renesans\Auth`

**Properties**

- `public readonly Renesans\Auth\EmailVerificationToken $token`
- `public readonly string $plainToken`

**Methods**

- `public function __construct(string $plainToken, Renesans\Auth\EmailVerificationToken $token)`
- `public function expiresAt(): int`
- `public function token(): Renesans\Auth\EmailVerificationToken`
- `public function userId(): string`

## `Renesans\Auth\EmailVerificationStoreInterface`

**interface** · namespace `Renesans\Auth`

**Methods**

- `public function consume(string $tokenHash, int $now): ?Renesans\Auth\EmailVerificationToken`
- `public function deleteByTokenHash(string $tokenHash): bool`
- `public function deleteForUser(string $userId): void`
- `public function findByTokenHash(string $tokenHash): ?Renesans\Auth\EmailVerificationToken`
- `public function gc(int $now): int`
- `public function save(Renesans\Auth\EmailVerificationToken $token): void`

## `Renesans\Auth\EmailVerificationToken`

**final readonly class** · namespace `Renesans\Auth`

**Properties**

- `public readonly ?string $email`
- `public readonly int $createdAt`
- `public readonly int $expiresAt`
- `public readonly string $tokenHash`
- `public readonly string $userId`

**Methods**

- `public function __construct(string $userId, string $tokenHash, int $expiresAt, int $createdAt = 0, ?string $email = null)`
- `public function isExpired(int $now): bool`

## `Renesans\Auth\GenericUser`

**final readonly class** · namespace `Renesans\Auth`

- Реализует: `Renesans\Auth\Contracts\UserInterface`

**Methods**

- `public function __construct(string $id, ?string $passwordHash = null, array $roles = [], array $permissions = [], array $attributes = [])`
- `public function getAttribute(string $key, mixed $default = null): mixed`
- `public function getAttributes(): array`
- `public function getAuthIdentifier(): string`
- `public function getAuthPassword(): ?string`
- `public function getEmail(): ?string`
- `public function getName(): ?string`
- `public function getPermissions(): array`
- `public function getRoles(): array`
- `public function hasAttribute(string $key): bool`
- `public function withAttributes(array $attributes): static`
- `public function withPassword(string $passwordHash): static`
- `public function withPermissions(array $permissions): static`
- `public function withRoles(array $roles): static`

## `Renesans\Auth\GuardInterface`

**interface** · namespace `Renesans\Auth`

**Methods**

- `public function authenticate(Psr\Http\Message\ServerRequestInterface $request): ?Renesans\Auth\Contracts\UserInterface`
- `public function login(Psr\Http\Message\ServerRequestInterface $request, Renesans\Auth\Contracts\UserInterface $user): void`
- `public function logout(Psr\Http\Message\ServerRequestInterface $request): void`

## `Renesans\Auth\GuardRegistry`

**final class** · namespace `Renesans\Auth`

**Methods**

- `public function __construct(array $guards = [])`
- `public function all(): array`
- `public function count(): int`
- `public function get(string $name): ?Renesans\Auth\GuardInterface`
- `public function getOrFail(string $name): Renesans\Auth\GuardInterface`
- `public function has(string $name): bool`
- `public function names(): array`
- `public function register(string $name, Renesans\Auth\GuardInterface $guard): Renesans\Auth\GuardRegistry`
- `public function remove(string $name): Renesans\Auth\GuardRegistry`

## `Renesans\Auth\InMemoryApiTokenStore`

**final class** · namespace `Renesans\Auth`

- Реализует: `Renesans\Auth\ApiTokenStoreInterface`

**Methods**

- `public function all(): array`
- `public function count(): int`
- `public function findById(string $id): ?Renesans\Auth\ApiToken`
- `public function findBySelector(string $selector): ?Renesans\Auth\ApiToken`
- `public function gc(int $now): int`
- `public function listForUser(string $userId): array`
- `public function revoke(string $id, int $revokedAt): ?Renesans\Auth\ApiToken`
- `public function revokeAllForUser(string $userId, int $revokedAt): int`
- `public function save(Renesans\Auth\ApiToken $token): void`
- `public function touchLastUsed(string $id, int $lastUsedAt): void`

## `Renesans\Auth\InMemoryEmailVerificationStore`

**final class** · namespace `Renesans\Auth`

- Реализует: `Renesans\Auth\EmailVerificationStoreInterface`

**Methods**

- `public function all(): array`
- `public function consume(string $tokenHash, int $now): ?Renesans\Auth\EmailVerificationToken`
- `public function count(): int`
- `public function deleteByTokenHash(string $tokenHash): bool`
- `public function deleteForUser(string $userId): void`
- `public function findByTokenHash(string $tokenHash): ?Renesans\Auth\EmailVerificationToken`
- `public function gc(int $now): int`
- `public function save(Renesans\Auth\EmailVerificationToken $token): void`

## `Renesans\Auth\InMemoryPasswordResetStore`

**final class** · namespace `Renesans\Auth`

- Реализует: `Renesans\Auth\PasswordResetStoreInterface`

**Methods**

- `public function all(): array`
- `public function consume(string $tokenHash, int $now): ?Renesans\Auth\PasswordResetToken`
- `public function count(): int`
- `public function deleteByTokenHash(string $tokenHash): bool`
- `public function deleteForUser(string $userId): void`
- `public function findByTokenHash(string $tokenHash): ?Renesans\Auth\PasswordResetToken`
- `public function gc(int $now): int`
- `public function save(Renesans\Auth\PasswordResetToken $token): void`

## `Renesans\Auth\InMemoryRememberTokenStore`

**final class** · namespace `Renesans\Auth`

- Реализует: `Renesans\Auth\RememberTokenStoreInterface`

**Methods**

- `public function all(): array`
- `public function consume(string $selector, string $validatorHash, int $now): Renesans\Auth\RememberTokenConsumeResult`
- `public function count(): int`
- `public function delete(string $selector): void`
- `public function deleteForUser(string $userId): void`
- `public function find(string $selector): ?Renesans\Auth\RememberToken`
- `public function gc(int $now): int`
- `public function save(Renesans\Auth\RememberToken $token): void`

## `Renesans\Auth\InMemoryUserProvider`

**final class** · namespace `Renesans\Auth`

- Реализует: `Renesans\Auth\UserProviderInterface`

**Methods**

- `public function add(Renesans\Auth\Contracts\UserInterface $user, array $credentials = []): void`
- `public function count(): int`
- `public function retrieveByCredentials(array $credentials): ?Renesans\Auth\Contracts\UserInterface`
- `public function retrieveById(string $id): ?Renesans\Auth\Contracts\UserInterface`
- `public function updatePassword(Renesans\Auth\Contracts\UserInterface $user, string $newPasswordHash): void`
- `public function users(): array`

## `Renesans\Auth\IssuedApiToken`

**final readonly class** · namespace `Renesans\Auth`

**Properties**

- `public readonly Renesans\Auth\ApiToken $token`
- `public readonly string $plainToken`

**Methods**

- `public function __construct(Renesans\Auth\ApiToken $token, string $plainToken)`
- `public function fingerprint(): string`
- `public function id(): string`
- `public function plainToken(): string`
- `public function token(): Renesans\Auth\ApiToken`
- `public function userId(): string`

## `Renesans\Auth\JwtGuard`

**final class** · namespace `Renesans\Auth`

- Реализует: `Renesans\Auth\GuardInterface`

**Methods**

- `public function __construct(Renesans\Auth\UserProviderInterface $provider, Renesans\Jwt\JwtManager $jwt, string $principalClaim = 'sub', ?Closure $clock = null)`
- `public function authenticate(Psr\Http\Message\ServerRequestInterface $request): ?Renesans\Auth\Contracts\UserInterface`
- `public function authenticateToken(string $token): ?Renesans\Auth\Contracts\UserInterface`
- `public static function bearerToken(Psr\Http\Message\ServerRequestInterface $request): ?string`
- `public static function hasBearer(Psr\Http\Message\ServerRequestInterface $request): bool`
- `public function issueToken(Renesans\Auth\Contracts\UserInterface $user, ?int $ttl = 3600, array $extraClaims = []): string`
- `public function login(Psr\Http\Message\ServerRequestInterface $request, Renesans\Auth\Contracts\UserInterface $user): void`
- `public function logout(Psr\Http\Message\ServerRequestInterface $request): void`
- `public function now(): int`
- `public function principalClaim(): string`

## `Renesans\Auth\PasswordAuthenticator`

**final class** · namespace `Renesans\Auth`

**Methods**

- `public function __construct(Renesans\Auth\UserProviderInterface $provider, Renesans\Password\PasswordHasher $hasher, Renesans\Auth\Audit\AuditLogInterface|Renesans\Auth\Audit\AuditTrail|null $audit = null)`
- `public function validate(array $credentials): ?Renesans\Auth\Contracts\UserInterface`

## `Renesans\Auth\PasswordResetException`

**class** · namespace `Renesans\Auth`

- Наследует: `Renesans\Auth\Contracts\AuthException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Auth\PasswordResetManager`

**final class** · namespace `Renesans\Auth`

**Methods**

- `public function __construct(Renesans\Auth\PasswordResetStoreInterface $store, Renesans\Auth\UserProviderInterface $provider, Renesans\Password\PasswordHasher $hasher, ?Renesans\Password\PasswordPolicy $policy = null, Renesans\Auth\PasswordResetOptions $options = new \Renesans\Auth\PasswordResetOptions(...), ?Closure $clock = null, Renesans\Auth\Audit\AuditLogInterface|Renesans\Auth\Audit\AuditTrail|null $audit = null, callable|array|null $revokers = null)`
- `public function addRevoker(callable $revoker): void`
- `public function gc(int $now): int`
- `public function now(): int`
- `public function options(): Renesans\Auth\PasswordResetOptions`
- `public function request(string $userId): Renesans\Auth\PasswordResetTokenResult`
- `public function resetPassword(string $plainToken, string $newPassword): ?Renesans\Auth\Contracts\UserInterface`
- `public function revokeForUser(string $userId): void`
- `public function validateToken(string $plainToken): ?string`

## `Renesans\Auth\PasswordResetOptions`

**final readonly class** · namespace `Renesans\Auth`

**Properties**

- `public readonly int $tokenBytes`
- `public readonly int $ttl`

**Methods**

- `public function __construct(int $ttl = 3600, int $tokenBytes = 32)`

## `Renesans\Auth\PasswordResetStoreInterface`

**interface** · namespace `Renesans\Auth`

**Methods**

- `public function consume(string $tokenHash, int $now): ?Renesans\Auth\PasswordResetToken`
- `public function deleteByTokenHash(string $tokenHash): bool`
- `public function deleteForUser(string $userId): void`
- `public function findByTokenHash(string $tokenHash): ?Renesans\Auth\PasswordResetToken`
- `public function gc(int $now): int`
- `public function save(Renesans\Auth\PasswordResetToken $token): void`

## `Renesans\Auth\PasswordResetToken`

**final readonly class** · namespace `Renesans\Auth`

**Properties**

- `public readonly int $createdAt`
- `public readonly int $expiresAt`
- `public readonly string $tokenHash`
- `public readonly string $userId`

**Methods**

- `public function __construct(string $userId, string $tokenHash, int $expiresAt, int $createdAt = 0)`
- `public function isExpired(int $now): bool`

## `Renesans\Auth\PasswordResetTokenResult`

**final readonly class** · namespace `Renesans\Auth`

**Properties**

- `public readonly Renesans\Auth\PasswordResetToken $token`
- `public readonly string $plainToken`

**Methods**

- `public function __construct(string $plainToken, Renesans\Auth\PasswordResetToken $token)`
- `public function expiresAt(): int`
- `public function token(): Renesans\Auth\PasswordResetToken`
- `public function userId(): string`

## `Renesans\Auth\RedisApiTokenStore`

**final class** · namespace `Renesans\Auth`

- Реализует: `Renesans\Auth\ApiTokenStoreInterface`

**Methods**

- `public function __construct(Renesans\Redis\RedisClient $redis, string $prefix = 'renesans:auth:api-token:', ?Closure $clock = null, int $touchIntervalSeconds = 60)`
- `public function count(): int`
- `public function findById(string $id): ?Renesans\Auth\ApiToken`
- `public function findBySelector(string $selector): ?Renesans\Auth\ApiToken`
- `public function gc(int $now): int`
- `public function listForUser(string $userId): array`
- `public function revoke(string $id, int $revokedAt): ?Renesans\Auth\ApiToken`
- `public function revokeAllForUser(string $userId, int $revokedAt): int`
- `public function save(Renesans\Auth\ApiToken $token): void`
- `public function touchLastUsed(string $id, int $lastUsedAt): void`

## `Renesans\Auth\RedisEmailVerificationStore`

**final class** · namespace `Renesans\Auth`

- Реализует: `Renesans\Auth\EmailVerificationStoreInterface`

**Methods**

- `public function __construct(Renesans\Redis\RedisClient $redis, string $prefix = 'renesans:auth:email-verification:', ?Closure $clock = null)`
- `public function consume(string $tokenHash, int $now): ?Renesans\Auth\EmailVerificationToken`
- `public function count(): int`
- `public function deleteByTokenHash(string $tokenHash): bool`
- `public function deleteForUser(string $userId): void`
- `public function findByTokenHash(string $tokenHash): ?Renesans\Auth\EmailVerificationToken`
- `public function gc(int $now): int`
- `public function save(Renesans\Auth\EmailVerificationToken $token): void`

## `Renesans\Auth\RedisPasswordResetStore`

**final class** · namespace `Renesans\Auth`

- Реализует: `Renesans\Auth\PasswordResetStoreInterface`

**Methods**

- `public function __construct(Renesans\Redis\RedisClient $redis, string $prefix = 'renesans:auth:password-reset:', ?Closure $clock = null)`
- `public function consume(string $tokenHash, int $now): ?Renesans\Auth\PasswordResetToken`
- `public function count(): int`
- `public function deleteByTokenHash(string $tokenHash): bool`
- `public function deleteForUser(string $userId): void`
- `public function findByTokenHash(string $tokenHash): ?Renesans\Auth\PasswordResetToken`
- `public function gc(int $now): int`
- `public function save(Renesans\Auth\PasswordResetToken $token): void`

## `Renesans\Auth\RedisRememberTokenStore`

**final class** · namespace `Renesans\Auth`

- Реализует: `Renesans\Auth\RememberTokenStoreInterface`

**Methods**

- `public function __construct(Renesans\Redis\RedisClient $redis, string $prefix = 'renesans:auth:remember:', ?Closure $clock = null)`
- `public function consume(string $selector, string $validatorHash, int $now): Renesans\Auth\RememberTokenConsumeResult`
- `public function count(): int`
- `public function delete(string $selector): void`
- `public function deleteForUser(string $userId): void`
- `public function find(string $selector): ?Renesans\Auth\RememberToken`
- `public function gc(int $now): int`
- `public function save(Renesans\Auth\RememberToken $token): void`

## `Renesans\Auth\RememberAuthenticationResult`

**final readonly class** · namespace `Renesans\Auth`

**Properties**

- `public readonly ?Renesans\Auth\Contracts\UserInterface $user`
- `public readonly ?Renesans\Cookie\Cookie $cookie`
- `public readonly ?Renesans\Cookie\Cookie $forgetCookie`
- `public readonly bool $viaRemember`

**Methods**

- `public function __construct(?Renesans\Auth\Contracts\UserInterface $user = null, ?Renesans\Cookie\Cookie $cookie = null, ?Renesans\Cookie\Cookie $forgetCookie = null, bool $viaRemember = false)`
- `public static function empty(): Renesans\Auth\RememberAuthenticationResult`
- `public function isAuthenticated(): bool`

## `Renesans\Auth\RememberMeGuard`

**final class** · namespace `Renesans\Auth`

- Реализует: `Renesans\Auth\GuardInterface`

**Methods**

- `public function __construct(Renesans\Auth\RememberMeManager $rememberMe, Renesans\Auth\SessionGuard $sessionGuard, string $contextGuard = 'session')`
- `public function authenticate(Psr\Http\Message\ServerRequestInterface $request): ?Renesans\Auth\Contracts\UserInterface`
- `public function authenticateResult(Psr\Http\Message\ServerRequestInterface $request): Renesans\Auth\RememberAuthenticationResult`
- `public function contextGuard(): string`
- `public function login(Psr\Http\Message\ServerRequestInterface $request, Renesans\Auth\Contracts\UserInterface $user): void`
- `public function logout(Psr\Http\Message\ServerRequestInterface $request): void`
- `public function rememberMe(): Renesans\Auth\RememberMeManager`
- `public function sessionGuard(): Renesans\Auth\SessionGuard`

## `Renesans\Auth\RememberMeManager`

**final class** · namespace `Renesans\Auth`

**Methods**

- `public function __construct(Renesans\Auth\RememberTokenStoreInterface $store, Renesans\Auth\UserProviderInterface $provider, Renesans\Auth\RememberMeOptions $options = new \Renesans\Auth\RememberMeOptions(...), ?Closure $clock = null)`
- `public function authenticate(Psr\Http\Message\ServerRequestInterface $request): Renesans\Auth\RememberAuthenticationResult`
- `public function clearForUser(string $userId): void`
- `public function forgetCookie(): Renesans\Cookie\Cookie`
- `public function getOptions(): Renesans\Auth\RememberMeOptions`
- `public function issueCookie(Renesans\Auth\Contracts\UserInterface $user): Renesans\Cookie\Cookie`
- `public function login(Psr\Http\Message\ServerRequestInterface $request, Renesans\Auth\Contracts\UserInterface $user): Renesans\Cookie\Cookie`
- `public function logout(Psr\Http\Message\ServerRequestInterface $request): ?Renesans\Cookie\Cookie`
- `public function now(): int`

## `Renesans\Auth\RememberMeOptions`

**final readonly class** · namespace `Renesans\Auth`

**Properties**

- `public readonly ?string $domain`
- `public readonly Renesans\Cookie\SameSite $sameSite`
- `public readonly bool $httpOnly`
- `public readonly bool $partitioned`
- `public readonly bool $secure`
- `public readonly int $lifetime`
- `public readonly int $selectorBytes`
- `public readonly int $validatorBytes`
- `public readonly string $cookieName`
- `public readonly string $path`

**Methods**

- `public function __construct(string $cookieName = 'renesans_remember', int $lifetime = 2592000, bool $secure = true, bool $httpOnly = true, Renesans\Cookie\SameSite $sameSite = Renesans\Cookie\SameSite::Lax, string $path = '/', ?string $domain = null, bool $partitioned = false, int $selectorBytes = 16, int $validatorBytes = 32)`
- `public static function default(): Renesans\Auth\RememberMeOptions`

## `Renesans\Auth\RememberToken`

**final readonly class** · namespace `Renesans\Auth`

**Methods**

- `public function __construct(string $selector, string $userId, string $validatorHash, int $expiresAt)`
- `public function getExpiresAt(): int`
- `public function getSelector(): string`
- `public function getUserId(): string`
- `public function getValidatorHash(): string`
- `public function isExpired(int $now): bool`

## `Renesans\Auth\RememberTokenConsumeResult`

**final readonly class** · namespace `Renesans\Auth`

**Cases / Constants**

- `public const string STATUS_CONSUMED = 'consumed'`
- `public const string STATUS_REJECTED = 'rejected'`
- `public const string STATUS_REUSE = 'reuse'`

**Properties**

- `public readonly ?Renesans\Auth\RememberToken $token`
- `public readonly ?string $reusedUserId`
- `public readonly string $status`

**Methods**

- `public static function consumed(Renesans\Auth\RememberToken $token): Renesans\Auth\RememberTokenConsumeResult`
- `public function isConsumed(): bool`
- `public function isReuse(): bool`
- `public static function rejected(): Renesans\Auth\RememberTokenConsumeResult`
- `public static function reused(string $userId): Renesans\Auth\RememberTokenConsumeResult`

## `Renesans\Auth\RememberTokenStoreInterface`

**interface** · namespace `Renesans\Auth`

**Methods**

- `public function consume(string $selector, string $validatorHash, int $now): Renesans\Auth\RememberTokenConsumeResult` — Atomically consumes a token only when the selector exists, is not expired and the validator hash matches. Implementations must record consumed selectors long enough to detect replay and report reuse with the user id.
- `public function delete(string $selector): void`
- `public function deleteForUser(string $userId): void`
- `public function find(string $selector): ?Renesans\Auth\RememberToken`
- `public function gc(int $now): int`
- `public function save(Renesans\Auth\RememberToken $token): void`

## `Renesans\Auth\RequireAbilityMiddleware`

**final class** · namespace `Renesans\Auth`

- Реализует: `Psr\Http\Server\MiddlewareInterface`

**Methods**

- `public function __construct(string $ability, Psr\Http\Message\ResponseInterface|callable|null $onUnauthenticated = null, Psr\Http\Message\ResponseInterface|callable|null $onForbidden = null, array $arguments = [])`
- `public function process(Psr\Http\Message\ServerRequestInterface $request, Psr\Http\Server\RequestHandlerInterface $handler): Psr\Http\Message\ResponseInterface`

## `Renesans\Auth\RequireAuthMiddleware`

**final class** · namespace `Renesans\Auth`

- Реализует: `Psr\Http\Server\MiddlewareInterface`

**Methods**

- `public function __construct(Psr\Http\Message\ResponseInterface|callable|null $onUnauthenticated = null)`
- `public function process(Psr\Http\Message\ServerRequestInterface $request, Psr\Http\Server\RequestHandlerInterface $handler): Psr\Http\Message\ResponseInterface`
- `public function unauthenticated(Psr\Http\Message\ServerRequestInterface $request): Psr\Http\Message\ResponseInterface`

## `Renesans\Auth\RequireRoleMiddleware`

**final class** · namespace `Renesans\Auth`

- Реализует: `Psr\Http\Server\MiddlewareInterface`

**Methods**

- `public function __construct(string $role, Psr\Http\Message\ResponseInterface|callable|null $onUnauthenticated = null, Psr\Http\Message\ResponseInterface|callable|null $onForbidden = null)`
- `public function process(Psr\Http\Message\ServerRequestInterface $request, Psr\Http\Server\RequestHandlerInterface $handler): Psr\Http\Message\ResponseInterface`

## `Renesans\Auth\SessionGuard`

**final class** · namespace `Renesans\Auth`

- Реализует: `Renesans\Auth\GuardInterface`

**Methods**

- `public function __construct(Renesans\Auth\UserProviderInterface $provider, string $sessionKey = 'auth.user_id')`
- `public function authenticate(Psr\Http\Message\ServerRequestInterface $request): ?Renesans\Auth\Contracts\UserInterface`
- `public function id(Psr\Http\Message\ServerRequestInterface $request): ?string`
- `public function login(Psr\Http\Message\ServerRequestInterface $request, Renesans\Auth\Contracts\UserInterface $user): void`
- `public function logout(Psr\Http\Message\ServerRequestInterface $request): void`
- `public function sessionKey(): string`

## `Renesans\Auth\UserProviderInterface`

**interface** · namespace `Renesans\Auth`

**Methods**

- `public function retrieveByCredentials(array $credentials): ?Renesans\Auth\Contracts\UserInterface`
- `public function retrieveById(string $id): ?Renesans\Auth\Contracts\UserInterface`
- `public function updatePassword(Renesans\Auth\Contracts\UserInterface $user, string $newPasswordHash): void`

