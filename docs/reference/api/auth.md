# Пакет `renesans/auth`

> Сгенерировано `scripts/generate-api-reference.php`. Не редактируйте вручную.

[← API Reference](index.md)

Namespace: `Renesans\Auth`, `Renesans\Auth\Audit`, `Renesans\Auth\Rbac`. Публичных типов: 79.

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
- `public readonly Renesans\Auth\UserInterface $user`

**Methods**

- `public function __construct(Renesans\Auth\UserInterface $user, Renesans\Auth\ApiToken $token)`
- `public function permissions(): array`
- `public function userId(): string`

## `Renesans\Auth\ApiTokenException`

**final class** · namespace `Renesans\Auth`

- Наследует: `Renesans\Auth\AuthException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Auth\ApiTokenGuard`

**final class** · namespace `Renesans\Auth`

- Реализует: `Renesans\Auth\GuardInterface`

**Methods**

- `public function __construct(Renesans\Auth\ApiTokenManager $manager, Renesans\Auth\UserProviderInterface $provider, bool $allowBearer = true, bool $allowApiKey = true, string $apiKeyHeader = 'X-API-Key')`
- `public function authenticate(Psr\Http\Message\ServerRequestInterface $request): ?Renesans\Auth\UserInterface`
- `public function authenticateResult(Psr\Http\Message\ServerRequestInterface $request): ?Renesans\Auth\ApiTokenAuthenticationResult`
- `public function authenticateToken(string $plainToken, ?int $now = null): ?Renesans\Auth\UserInterface`
- `public function authenticateTokenResult(string $plainToken, ?int $now = null): ?Renesans\Auth\ApiTokenAuthenticationResult`
- `public function hasToken(Psr\Http\Message\ServerRequestInterface $request): bool`
- `public function issueToken(string $userId, string $name, ?array $permissions = null, ?int $expiresAt = null, array $metadata = []): Renesans\Auth\IssuedApiToken`
- `public function login(Psr\Http\Message\ServerRequestInterface $request, Renesans\Auth\UserInterface $user): void`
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

**Properties**

- `public readonly ?int $defaultTtl`
- `public readonly int $selectorBytes`
- `public readonly int $tokenBytes`
- `public readonly string $prefix`

**Methods**

- `public function __construct(string $prefix = 'rnsp_', ?int $defaultTtl = null, int $selectorBytes = 16, int $tokenBytes = 32)`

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

## `Renesans\Auth\Audit\AuditAction`

**final class** · namespace `Renesans\Auth\Audit`

**Cases / Constants**

- `public const string ACTOR_ANONYMOUS = 'anonymous'`
- `public const string ACTOR_API_TOKEN = 'api_token'`
- `public const string ACTOR_SYSTEM = 'system'`
- `public const string ACTOR_USER = 'user'`
- `public const string API_TOKEN_ISSUED = 'api_token.issued'`
- `public const string API_TOKEN_REVOKED = 'api_token.revoked'`
- `public const string API_TOKEN_REVOKED_ALL = 'api_token.revoked_all'`
- `public const string API_TOKEN_ROTATED = 'api_token.rotated'`
- `public const string AUTH_LOGIN_FAILED = 'auth.login.failed'`
- `public const string AUTH_LOGIN_SUCCESS = 'auth.login.success'`
- `public const string AUTH_LOGOUT = 'auth.logout'`
- `public const string PASSWORD_CHANGED = 'password.changed'`
- `public const string PASSWORD_RESET_COMPLETED = 'password.reset.completed'`
- `public const string PASSWORD_RESET_FAILED = 'password.reset.failed'`
- `public const string PASSWORD_RESET_REQUESTED = 'password.reset.requested'`
- `public const string RBAC_PERMISSION_IMPLICATIONS_UPDATED = 'rbac.permission.implications_updated'`
- `public const string RBAC_ROLE_ADDED = 'rbac.role.added'`
- `public const string RBAC_ROLE_PARENTS_UPDATED = 'rbac.role.parents_updated'`
- `public const string RBAC_ROLE_PERMISSIONS_UPDATED = 'rbac.role.permissions_updated'`
- `public const string RBAC_ROLE_PERMISSION_GRANTED = 'rbac.role.permission_granted'`
- `public const string RBAC_ROLE_PERMISSION_REVOKED = 'rbac.role.permission_revoked'`
- `public const string RBAC_ROLE_REMOVED = 'rbac.role.removed'`
- `public const string SESSION_INVALIDATED = 'session.invalidated'`
- `public const string TWO_FACTOR_DISABLED = 'two_factor.disabled'`
- `public const string TWO_FACTOR_ENABLED = 'two_factor.enabled'`
- `public const string TWO_FACTOR_VERIFY_FAILED = 'two_factor.verify_failed'`
- `public const string WEBAUTHN_AUTHENTICATED = 'webauthn.authenticated'`
- `public const string WEBAUTHN_AUTH_FAILED = 'webauthn.auth_failed'`
- `public const string WEBAUTHN_REGISTERED = 'webauthn.registered'`
- `public const string WEBAUTHN_REGISTRATION_FAILED = 'webauthn.registration_failed'`
- `public const string WEBAUTHN_REMOVED = 'webauthn.removed'`
- `public const string WEBAUTHN_REMOVE_FAILED = 'webauthn.remove_failed'`

## `Renesans\Auth\Audit\AuditEvent`

**final readonly class** · namespace `Renesans\Auth\Audit`

**Properties**

- `public readonly ?string $actorId`
- `public readonly ?string $ip`
- `public readonly ?string $requestId`
- `public readonly ?string $resource`
- `public readonly array $metadata`
- `public readonly int $timestamp`
- `public readonly string $action`
- `public readonly string $actorType`
- `public readonly string $outcome`

**Methods**

- `public function __construct(int $timestamp, ?string $actorId, string $actorType, string $action, ?string $resource = null, ?string $ip = null, ?string $requestId = null, string $outcome = Renesans\Auth\Audit\AuditOutcome::SUCCESS, array $metadata = [])`
- `public function toArray(): array`
- `public function withMetadata(array $metadata): Renesans\Auth\Audit\AuditEvent`

## `Renesans\Auth\Audit\AuditLogInterface`

**interface** · namespace `Renesans\Auth\Audit`

**Methods**

- `public function record(Renesans\Auth\Audit\AuditEvent $event): void`

## `Renesans\Auth\Audit\AuditLogReaderInterface`

**interface** · namespace `Renesans\Auth\Audit`

- Расширяет интерфейсы: `Renesans\Auth\Audit\AuditLogInterface`

**Methods**

- `public function find(Renesans\Auth\Audit\AuditQuery $query = new \Renesans\Auth\Audit\AuditQuery(...)): array`
- `public function stream(Renesans\Auth\Audit\AuditQuery $query = new \Renesans\Auth\Audit\AuditQuery(...)): iterable`

## `Renesans\Auth\Audit\AuditOutcome`

**final class** · namespace `Renesans\Auth\Audit`

**Cases / Constants**

- `public const string DENIED = 'denied'`
- `public const string FAILURE = 'failure'`
- `public const string SUCCESS = 'success'`

## `Renesans\Auth\Audit\AuditQuery`

**final readonly class** · namespace `Renesans\Auth\Audit`

**Properties**

- `public readonly ?int $limit`
- `public readonly ?int $since`
- `public readonly ?int $until`
- `public readonly ?string $action`
- `public readonly ?string $actorId`
- `public readonly ?string $outcome`
- `public readonly ?string $resource`
- `public readonly int $offset`

**Methods**

- `public function __construct(?string $action = null, ?string $actorId = null, ?string $outcome = null, ?string $resource = null, ?int $since = null, ?int $until = null, ?int $limit = null, int $offset = 0)`
- `public function matches(Renesans\Auth\Audit\AuditEvent $event): bool`

## `Renesans\Auth\Audit\AuditTrail`

**final class** · namespace `Renesans\Auth\Audit`

**Methods**

- `public function __construct(Renesans\Auth\Audit\AuditLogInterface $log = new \Renesans\Auth\Audit\NullAuditLog(...), ?Closure $clock = null)`
- `public function log(): Renesans\Auth\Audit\AuditLogInterface`
- `public function now(): int`
- `public function record(string $action, string $outcome = Renesans\Auth\Audit\AuditOutcome::SUCCESS, ?string $actorId = null, string $actorType = Renesans\Auth\Audit\AuditAction::ACTOR_SYSTEM, ?Psr\Http\Message\ServerRequestInterface $request = null, ?string $resource = null, array $metadata = []): Renesans\Auth\Audit\AuditEvent`
- `public static function resolve(Renesans\Auth\Audit\AuditLogInterface|Renesans\Auth\Audit\AuditTrail|null $audit, ?Closure $clock = null): Renesans\Auth\Audit\AuditTrail`

## `Renesans\Auth\Audit\CallableAuditLog`

**final class** · namespace `Renesans\Auth\Audit`

- Реализует: `Renesans\Auth\Audit\AuditLogInterface`

**Methods**

- `public function __construct(callable $sink)`
- `public function record(Renesans\Auth\Audit\AuditEvent $event): void`

## `Renesans\Auth\Audit\InMemoryAuditLog`

**final class** · namespace `Renesans\Auth\Audit`

- Реализует: `Renesans\Auth\Audit\AuditLogInterface`, `Renesans\Auth\Audit\AuditLogReaderInterface`

**Methods**

- `public function all(): array`
- `public function clear(): void`
- `public function count(): int`
- `public function find(Renesans\Auth\Audit\AuditQuery $query = new \Renesans\Auth\Audit\AuditQuery(...)): array`
- `public function record(Renesans\Auth\Audit\AuditEvent $event): void`
- `public function stream(Renesans\Auth\Audit\AuditQuery $query = new \Renesans\Auth\Audit\AuditQuery(...)): iterable`

## `Renesans\Auth\Audit\NullAuditLog`

**final class** · namespace `Renesans\Auth\Audit`

- Реализует: `Renesans\Auth\Audit\AuditLogInterface`, `Renesans\Auth\Audit\AuditLogReaderInterface`

**Methods**

- `public function find(Renesans\Auth\Audit\AuditQuery $query = new \Renesans\Auth\Audit\AuditQuery(...)): array`
- `public function record(Renesans\Auth\Audit\AuditEvent $event): void`
- `public function stream(Renesans\Auth\Audit\AuditQuery $query = new \Renesans\Auth\Audit\AuditQuery(...)): iterable`

## `Renesans\Auth\Audit\PsrAuditLogger`

**final class** · namespace `Renesans\Auth\Audit`

- Реализует: `Renesans\Auth\Audit\AuditLogInterface`

**Methods**

- `public function __construct(Psr\Log\LoggerInterface $logger, string $level = Psr\Log\LogLevel::INFO, string $failureLevel = Psr\Log\LogLevel::WARNING)`
- `public function record(Renesans\Auth\Audit\AuditEvent $event): void`

## `Renesans\Auth\Audit\SensitiveDataMasker`

**final class** · namespace `Renesans\Auth\Audit`

**Cases / Constants**

- `public const string REDACTED = '[REDACTED]'`

**Methods**

- `public static function maskMetadata(array $metadata): array`
- `public static function maskString(string $value): string`

## `Renesans\Auth\AuthContext`

**final readonly class** · namespace `Renesans\Auth`

**Properties**

- `public readonly ?Renesans\Auth\UserInterface $user`
- `public readonly ?array $apiTokenPermissions`
- `public readonly Renesans\Auth\Gate $gate`
- `public readonly bool $viaRemember`
- `public readonly string $guard`

**Methods**

- `public function __construct(?Renesans\Auth\UserInterface $user, string $guard, Renesans\Auth\Gate $gate, bool $viaRemember = false, ?array $apiTokenPermissions = null)`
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
- `public function user(): ?Renesans\Auth\UserInterface`
- `public function viaRemember(): bool`

## `Renesans\Auth\AuthException`

**class** · namespace `Renesans\Auth`

- Наследует: `RuntimeException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Auth\AuthManager`

**final class** · namespace `Renesans\Auth`

**Methods**

- `public function __construct(Renesans\Auth\SessionGuard $sessionGuard, Renesans\Auth\PasswordAuthenticator $authenticator, ?Renesans\Auth\JwtGuard $jwtGuard = null, ?Renesans\Auth\RememberMeManager $rememberMe = null, ?Renesans\Auth\Gate $gate = null, ?Renesans\Auth\ApiTokenGuard $apiTokenGuard = null, ?Renesans\Auth\GuardRegistry $guards = null, Renesans\Auth\Rbac\AccessControlRegistryInterface|Renesans\Auth\Rbac\AccessControl|null $accessControl = null, Renesans\Auth\Audit\AuditLogInterface|Renesans\Auth\Audit\AuditTrail|null $audit = null)`
- `public function accessControl(): ?Renesans\Auth\Rbac\AccessControl`
- `public function apiTokenGuard(): ?Renesans\Auth\ApiTokenGuard`
- `public function attempt(Psr\Http\Message\ServerRequestInterface $request, array $credentials, bool $remember = false): ?Renesans\Auth\UserInterface`
- `public function auditTrail(): Renesans\Auth\Audit\AuditTrail`
- `public function authenticate(Psr\Http\Message\ServerRequestInterface $request, ?string $guard = null): Renesans\Auth\AuthContext`
- `public function authenticateChain(Psr\Http\Message\ServerRequestInterface $request, array $guardNames): Renesans\Auth\AuthContext`
- `public function authenticateUsing(Psr\Http\Message\ServerRequestInterface $request, string $guard): Renesans\Auth\AuthContext`
- `public function authorize(Psr\Http\Message\ServerRequestInterface $request, string $ability, mixed ...$arguments): void`
- `public function can(Psr\Http\Message\ServerRequestInterface $request, string $ability, mixed ...$arguments): bool`
- `public function check(Psr\Http\Message\ServerRequestInterface $request): bool`
- `public function context(Psr\Http\Message\ServerRequestInterface $request): Renesans\Auth\AuthContext`
- `public function gate(): Renesans\Auth\Gate`
- `public function guard(string $name): Renesans\Auth\GuardInterface`
- `public function guards(): Renesans\Auth\GuardRegistry`
- `public function guest(Psr\Http\Message\ServerRequestInterface $request): bool`
- `public function id(Psr\Http\Message\ServerRequestInterface $request): ?string`
- `public function login(Psr\Http\Message\ServerRequestInterface $request, Renesans\Auth\UserInterface $user, bool $remember = false, string $method = 'session'): void`
- `public function logout(Psr\Http\Message\ServerRequestInterface $request): void`
- `public function queueCookie(Psr\Http\Message\ServerRequestInterface $request, Renesans\Cookie\Cookie $cookie): void`
- `public function user(Psr\Http\Message\ServerRequestInterface $request): ?Renesans\Auth\UserInterface`

## `Renesans\Auth\AuthMiddleware`

**final class** · namespace `Renesans\Auth`

- Реализует: `Psr\Http\Server\MiddlewareInterface`

**Methods**

- `public function __construct(Renesans\Auth\AuthManager $manager)`
- `public static function contextFromRequest(Psr\Http\Message\ServerRequestInterface $request): ?Renesans\Auth\AuthContext`
- `public function process(Psr\Http\Message\ServerRequestInterface $request, Psr\Http\Server\RequestHandlerInterface $handler): Psr\Http\Message\ResponseInterface`

## `Renesans\Auth\AuthenticationException`

**final class** · namespace `Renesans\Auth`

- Наследует: `Renesans\Auth\AuthException`
- Реализует: `Stringable`, `Throwable`

**Methods**

- `public function __construct(string $message = 'Authentication failed.', int $code = 401, ?Throwable $previous = null)`

## `Renesans\Auth\AuthorizationException`

**final class** · namespace `Renesans\Auth`

- Наследует: `Renesans\Auth\AuthException`
- Реализует: `Stringable`, `Throwable`

**Methods**

- `public function __construct(?string $ability = null, ?Renesans\Auth\UserInterface $user = null, string $message = '')`
- `public function getAbility(): ?string`
- `public function getUser(): ?Renesans\Auth\UserInterface`

## `Renesans\Auth\EmailVerificationException`

**class** · namespace `Renesans\Auth`

- Наследует: `Renesans\Auth\AuthException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Auth\EmailVerificationManager`

**final class** · namespace `Renesans\Auth`

**Methods**

- `public function __construct(Renesans\Auth\EmailVerificationStoreInterface $store, Renesans\Auth\UserProviderInterface $provider, Renesans\Auth\EmailVerificationOptions $options = new \Renesans\Auth\EmailVerificationOptions(...), ?Closure $clock = null, ?callable $onVerified = null)`
- `public function gc(int $now): int`
- `public function now(): int`
- `public function options(): Renesans\Auth\EmailVerificationOptions`
- `public function request(string $userId): Renesans\Auth\EmailVerificationResult`
- `public function revokeForUser(string $userId): void`
- `public function validateToken(string $plainToken): ?string`
- `public function verify(string $plainToken): ?Renesans\Auth\UserInterface`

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

- `public readonly int $createdAt`
- `public readonly int $expiresAt`
- `public readonly string $tokenHash`
- `public readonly string $userId`

**Methods**

- `public function __construct(string $userId, string $tokenHash, int $expiresAt, int $createdAt = 0)`
- `public function isExpired(int $now): bool`

## `Renesans\Auth\Gate`

**final class** · namespace `Renesans\Auth`

**Methods**

- `public function __construct(Renesans\Auth\Rbac\AccessControlRegistryInterface|Renesans\Auth\Rbac\AccessControl|null $accessControl = null)`
- `public function accessControl(): ?Renesans\Auth\Rbac\AccessControl`
- `public function allows(?Renesans\Auth\UserInterface $user, string $ability, mixed ...$arguments): bool`
- `public function allowsPermission(?Renesans\Auth\UserInterface $user, string $permission): bool`
- `public function allowsRole(?Renesans\Auth\UserInterface $user, string $role): bool`
- `public function allowsWithPermissions(?Renesans\Auth\UserInterface $user, ?array $apiTokenPermissions, string $ability, mixed ...$arguments): bool`
- `public function authorize(?Renesans\Auth\UserInterface $user, string $ability, mixed ...$arguments): void`
- `public function authorizeWithPermissions(?Renesans\Auth\UserInterface $user, ?array $apiTokenPermissions, string $ability, mixed ...$arguments): void`
- `public function define(string $ability, callable $callback): Renesans\Auth\Gate`
- `public function denies(?Renesans\Auth\UserInterface $user, string $ability, mixed ...$arguments): bool`
- `public function policy(string $modelClass, callable|object $policy): Renesans\Auth\Gate`
- `public function useAccessControl(Renesans\Auth\Rbac\AccessControlRegistryInterface|Renesans\Auth\Rbac\AccessControl|null $accessControl): Renesans\Auth\Gate`

## `Renesans\Auth\GenericUser`

**final readonly class** · namespace `Renesans\Auth`

- Реализует: `Renesans\Auth\UserInterface`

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

- `public function authenticate(Psr\Http\Message\ServerRequestInterface $request): ?Renesans\Auth\UserInterface`
- `public function login(Psr\Http\Message\ServerRequestInterface $request, Renesans\Auth\UserInterface $user): void`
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

- `public function add(Renesans\Auth\UserInterface $user, array $credentials = []): void`
- `public function count(): int`
- `public function retrieveByCredentials(array $credentials): ?Renesans\Auth\UserInterface`
- `public function retrieveById(string $id): ?Renesans\Auth\UserInterface`
- `public function updatePassword(Renesans\Auth\UserInterface $user, string $newPasswordHash): void`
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
- `public function authenticate(Psr\Http\Message\ServerRequestInterface $request): ?Renesans\Auth\UserInterface`
- `public function authenticateToken(string $token): ?Renesans\Auth\UserInterface`
- `public static function bearerToken(Psr\Http\Message\ServerRequestInterface $request): ?string`
- `public static function hasBearer(Psr\Http\Message\ServerRequestInterface $request): bool`
- `public function issueToken(Renesans\Auth\UserInterface $user, ?int $ttl = 3600, array $extraClaims = []): string`
- `public function login(Psr\Http\Message\ServerRequestInterface $request, Renesans\Auth\UserInterface $user): void`
- `public function logout(Psr\Http\Message\ServerRequestInterface $request): void`
- `public function now(): int`
- `public function principalClaim(): string`

## `Renesans\Auth\PasskeyAuthenticationResult`

**final readonly class** · namespace `Renesans\Auth`

**Properties**

- `public readonly Renesans\Auth\UserInterface $user`
- `public readonly Renesans\WebAuthn\AuthenticatedCredential $credential`
- `public readonly bool $remember`

**Methods**

- `public function __construct(Renesans\WebAuthn\AuthenticatedCredential $credential, Renesans\Auth\UserInterface $user, bool $remember = false)`
- `public function credential(): Renesans\WebAuthn\AuthenticatedCredential`
- `public function remember(): bool`
- `public function user(): Renesans\Auth\UserInterface`
- `public function userId(): string`

## `Renesans\Auth\PasskeyAuthenticator`

**final class** · namespace `Renesans\Auth`

- Наследует: `Renesans\Auth\PasskeyLoginService`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Auth\PasskeyException`

**final class** · namespace `Renesans\Auth`

- Наследует: `Renesans\Auth\AuthException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Auth\PasskeyLoginService`

**class** · namespace `Renesans\Auth`

**Methods**

- `public function __construct(Renesans\WebAuthn\WebAuthnManager $webauthn, Renesans\Auth\UserProviderInterface $provider, Renesans\Auth\AuthManager $authManager, ?Closure $clock = null, ?Renesans\WebAuthn\CredentialStoreInterface $credentialStore = null, Renesans\Auth\Audit\AuditLogInterface|Renesans\Auth\Audit\AuditTrail|null $audit = null)`
- `public function beginAuthentication(?string $userId = null, ?array $allowCredentialIds = null): Renesans\WebAuthn\AuthenticationOptions`
- `public function beginRegistration(string $userId, string $userName, string $displayName, ?array $excludeCredentialIds = []): Renesans\WebAuthn\RegistrationOptions`
- `public function beginRegistrationForUser(Renesans\Auth\UserInterface $user, ?array $excludeCredentialIds = []): Renesans\WebAuthn\RegistrationOptions`
- `public function finishAuthentication(Psr\Http\Message\ServerRequestInterface $request, Renesans\WebAuthn\AuthenticationResponse $response, bool $remember = false): Renesans\Auth\PasskeyAuthenticationResult`
- `public function finishAuthenticationFromJson(Psr\Http\Message\ServerRequestInterface $request, array|string $json, bool $remember = false): Renesans\Auth\PasskeyAuthenticationResult`
- `public function finishRegistration(Renesans\WebAuthn\RegistrationResponse $response): Renesans\WebAuthn\RegisteredCredential`
- `public function finishRegistrationFromJson(array|string $json): Renesans\WebAuthn\RegisteredCredential`
- `public function now(): int`
- `public function registerPasskeyForUser(Renesans\Auth\UserInterface $user, ?array $excludeCredentialIds = []): Renesans\WebAuthn\RegistrationOptions`
- `public function removePasskey(string $credentialId, ?string $userId = null): bool`
- `public function webauthn(): Renesans\WebAuthn\WebAuthnManager`

## `Renesans\Auth\PasswordAuthenticator`

**final class** · namespace `Renesans\Auth`

**Methods**

- `public function __construct(Renesans\Auth\UserProviderInterface $provider, Renesans\Password\PasswordHasher $hasher, Renesans\Auth\Audit\AuditLogInterface|Renesans\Auth\Audit\AuditTrail|null $audit = null)`
- `public function validate(array $credentials): ?Renesans\Auth\UserInterface`

## `Renesans\Auth\PasswordResetException`

**class** · namespace `Renesans\Auth`

- Наследует: `Renesans\Auth\AuthException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Auth\PasswordResetManager`

**final class** · namespace `Renesans\Auth`

**Methods**

- `public function __construct(Renesans\Auth\PasswordResetStoreInterface $store, Renesans\Auth\UserProviderInterface $provider, Renesans\Password\PasswordHasher $hasher, ?Renesans\Password\PasswordPolicy $policy = null, Renesans\Auth\PasswordResetOptions $options = new \Renesans\Auth\PasswordResetOptions(...), ?Closure $clock = null, Renesans\Auth\Audit\AuditLogInterface|Renesans\Auth\Audit\AuditTrail|null $audit = null)`
- `public function gc(int $now): int`
- `public function now(): int`
- `public function options(): Renesans\Auth\PasswordResetOptions`
- `public function request(string $userId): Renesans\Auth\PasswordResetTokenResult`
- `public function resetPassword(string $plainToken, string $newPassword): ?Renesans\Auth\UserInterface`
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

## `Renesans\Auth\Rbac\AccessControl`

**final class** · namespace `Renesans\Auth\Rbac`

**Methods**

- `public function __construct(Renesans\Auth\Rbac\AccessControlRegistryInterface $registry)`
- `public function allowsPermission(array $roles, array $directPermissions, string $permission): bool`
- `public function allowsPermissionForUser(Renesans\Auth\UserInterface $user, string $permission): bool`
- `public function allowsRole(array $roles, string $role): bool`
- `public function allowsRoleForUser(Renesans\Auth\UserInterface $user, string $role): bool`
- `public function effectivePermissions(array $roles, array $directPermissions = []): array`
- `public function effectiveRoles(array $roles): array`
- `public function invalidateCache(): void`
- `public function registry(): Renesans\Auth\Rbac\AccessControlRegistryInterface`

## `Renesans\Auth\Rbac\AccessControlRegistryInterface`

**interface** · namespace `Renesans\Auth\Rbac`

**Methods**

- `public function hasRole(string $role): bool`
- `public function implicationsOf(string $permission): array`
- `public function parentsOf(string $role): array`
- `public function permissions(): array`
- `public function permissionsOf(string $role): array`
- `public function roles(): array`

## `Renesans\Auth\Rbac\ConnectionAccessControlExecutor`

**final class** · namespace `Renesans\Auth\Rbac`

Adapter that exposes a Renesans\\Database\\ConnectionInterface compatible connection through the minimal RbacSqlExecutorInterface contract. The connection is duck-typed on purpose: renesans/auth does not declare renesans/database as a required dependency. The expected object provides query(), execute(), transaction() and getDriverName() methods.

- Реализует: `Renesans\Auth\Rbac\RbacSqlExecutorInterface`

**Methods**

- `public function __construct(object $connection)`
- `public function driverName(): string`
- `public function execute(string $sql, array $params = []): int`
- `public function select(string $sql, array $params = []): array`
- `public function transaction(callable $callback): mixed`

## `Renesans\Auth\Rbac\DatabaseAccessControlRegistry`

**final class** · namespace `Renesans\Auth\Rbac`

- Реализует: `Renesans\Auth\Rbac\AccessControlRegistryInterface`, `Renesans\Auth\Rbac\MutableAccessControlRegistryInterface`, `Renesans\Auth\Rbac\RevisionAwareAccessControlRegistryInterface`

**Methods**

- `public function __construct(Renesans\Auth\Rbac\RbacSqlExecutorInterface $executor, string $tablePrefix = '', Renesans\Auth\Audit\AuditLogInterface|Renesans\Auth\Audit\AuditTrail|null $audit = null, ?Closure $clock = null)`
- `public function addPermissionToRole(string $role, string $permission): void`
- `public function addRole(string $role, array $parents = [], array $permissions = []): void`
- `public function addRoleParent(string $role, string $parent): void`
- `public function assignRole(string $userId, string $role): void`
- `public function childrenOf(string $role): array`
- `public function createPermission(string $permission, ?string $description = null): void`
- `public function createRole(string $role, ?string $description = null, array $parents = [], array $permissions = []): void`
- `public function deletePermission(string $permission): void`
- `public function deleteRole(string $role): void`
- `public function driverName(): string`
- `public function ensureSchema(): void`
- `public function getPermission(string $permission): ?array`
- `public function getPermissions(): array`
- `public function getRole(string $role): ?array`
- `public function getRoles(): array`
- `public function grantRolePermission(string $role, string $permission): void`
- `public function hasPermission(string $permission): bool`
- `public function hasRole(string $role): bool`
- `public function implicationsOf(string $permission): array`
- `public function invalidateCache(): void`
- `public function parentsOf(string $role): array`
- `public function permissions(): array`
- `public function permissionsOf(string $role): array`
- `public function removePermissionFromRole(string $role, string $permission): void`
- `public function removeRole(string $role): void`
- `public function removeRoleParent(string $role, string $parent): void`
- `public function revision(): int`
- `public function revokeRole(string $userId, string $role): void`
- `public function revokeRolePermission(string $role, string $permission): void`
- `public function roles(): array`
- `public function rolesForUser(string $userId): array`
- `public function schemaSql(?string $driver = null): array`
- `public function setPermissionImplications(string $permission, array $implies): void`
- `public function setRoleParents(string $role, array $parents): void`
- `public function setRolePermissions(string $role, array $permissions): void`
- `public function tablePrefix(): string`
- `public function tables(): array`
- `public function updateRole(string $role, ?string $description = null, ?array $parents = null, ?array $permissions = null): void`
- `public function userHasRole(string $userId, string $role): bool`
- `public function usersForRole(string $role): array`

## `Renesans\Auth\Rbac\InMemoryAccessControlRegistry`

**final class** · namespace `Renesans\Auth\Rbac`

- Реализует: `Renesans\Auth\Rbac\AccessControlRegistryInterface`, `Renesans\Auth\Rbac\MutableAccessControlRegistryInterface`, `Renesans\Auth\Rbac\RevisionAwareAccessControlRegistryInterface`

**Methods**

- `public function __construct(array $config = [], Renesans\Auth\Audit\AuditLogInterface|Renesans\Auth\Audit\AuditTrail|null $audit = null, ?Closure $clock = null)`
- `public function addRole(string $role, array $parents = [], array $permissions = []): void`
- `public static function fromConfig(array $config, Renesans\Auth\Audit\AuditLogInterface|Renesans\Auth\Audit\AuditTrail|null $audit = null, ?Closure $clock = null): Renesans\Auth\Rbac\InMemoryAccessControlRegistry`
- `public function grantRolePermission(string $role, string $permission): void`
- `public function hasRole(string $role): bool`
- `public function implicationsOf(string $permission): array`
- `public function invalidateCache(): void`
- `public function parentsOf(string $role): array`
- `public function permissions(): array`
- `public function permissionsOf(string $role): array`
- `public function removeRole(string $role): void`
- `public function revision(): int`
- `public function revokeRolePermission(string $role, string $permission): void`
- `public function roles(): array`
- `public function setPermissionImplications(string $permission, array $implies): void`
- `public function setRoleParents(string $role, array $parents): void`
- `public function setRolePermissions(string $role, array $permissions): void`

## `Renesans\Auth\Rbac\MutableAccessControlRegistryInterface`

**interface** · namespace `Renesans\Auth\Rbac`

- Расширяет интерфейсы: `Renesans\Auth\Rbac\AccessControlRegistryInterface`

**Methods**

- `public function addRole(string $role, array $parents = [], array $permissions = []): void`
- `public function grantRolePermission(string $role, string $permission): void`
- `public function invalidateCache(): void`
- `public function removeRole(string $role): void`
- `public function revokeRolePermission(string $role, string $permission): void`
- `public function setPermissionImplications(string $permission, array $implies): void`
- `public function setRoleParents(string $role, array $parents): void`
- `public function setRolePermissions(string $role, array $permissions): void`

## `Renesans\Auth\Rbac\PermissionMatcher`

**final class** · namespace `Renesans\Auth\Rbac`

**Methods**

- `public static function matches(string $granted, string $required): bool` — Matches a required permission against a granted permission pattern. Supports the global wildcard "\*" and partial "\*" wildcards such as "posts.\*" or "posts.\*.read".
- `public static function matchesLegacy(string $granted, string $required): bool` — Legacy exact matching with only the global "\*" wildcard.

## `Renesans\Auth\Rbac\RbacSchema`

**final class** · namespace `Renesans\Auth\Rbac`

**Cases / Constants**

- `public const array ALL = [0 => 'rbac_roles', 1 => 'rbac_permissions', 2 => 'rbac_role_permissions', 3 => 'rbac_role_parents', 4 => 'rbac_permission_implications', 5 => 'rbac_user_roles', 6 => 'rbac_meta']`
- `public const string META = 'rbac_meta'`
- `public const string PERMISSIONS = 'rbac_permissions'`
- `public const string PERMISSION_IMPLICATIONS = 'rbac_permission_implications'`
- `public const string ROLES = 'rbac_roles'`
- `public const string ROLE_PARENTS = 'rbac_role_parents'`
- `public const string ROLE_PERMISSIONS = 'rbac_role_permissions'`
- `public const string USER_ROLES = 'rbac_user_roles'`

**Methods**

- `public function __construct(string $tablePrefix = '')`
- `public function downSql(string $driver): array`
- `public static function normalizeDriver(string $driver): string`
- `public function statements(string $driver): array`
- `public function table(string $logicalName): string`
- `public function tablePrefix(): string`
- `public function tables(): array`
- `public function upSql(string $driver): array`
- `public static function validateName(string $name): void`

## `Renesans\Auth\Rbac\RbacSqlExecutorInterface`

**interface** · namespace `Renesans\Auth\Rbac`

**Methods**

- `public function driverName(): string`
- `public function execute(string $sql, array $params = []): int`
- `public function select(string $sql, array $params = []): array`
- `public function transaction(callable $callback): mixed`

## `Renesans\Auth\Rbac\RevisionAwareAccessControlRegistryInterface`

**interface** · namespace `Renesans\Auth\Rbac`

- Расширяет интерфейсы: `Renesans\Auth\Rbac\AccessControlRegistryInterface`

**Methods**

- `public function revision(): int`

## `Renesans\Auth\RedisApiTokenStore`

**final class** · namespace `Renesans\Auth`

- Реализует: `Renesans\Auth\ApiTokenStoreInterface`

**Methods**

- `public function __construct(Renesans\Redis\RedisClient $redis, string $prefix = 'renesans:auth:api-token:', ?Closure $clock = null)`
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
- `public function count(): int`
- `public function delete(string $selector): void`
- `public function deleteForUser(string $userId): void`
- `public function find(string $selector): ?Renesans\Auth\RememberToken`
- `public function gc(int $now): int`
- `public function save(Renesans\Auth\RememberToken $token): void`

## `Renesans\Auth\RememberAuthenticationResult`

**final readonly class** · namespace `Renesans\Auth`

**Properties**

- `public readonly ?Renesans\Auth\UserInterface $user`
- `public readonly ?Renesans\Cookie\Cookie $cookie`
- `public readonly ?Renesans\Cookie\Cookie $forgetCookie`
- `public readonly bool $viaRemember`

**Methods**

- `public function __construct(?Renesans\Auth\UserInterface $user = null, ?Renesans\Cookie\Cookie $cookie = null, ?Renesans\Cookie\Cookie $forgetCookie = null, bool $viaRemember = false)`
- `public static function empty(): Renesans\Auth\RememberAuthenticationResult`
- `public function isAuthenticated(): bool`

## `Renesans\Auth\RememberMeGuard`

**final class** · namespace `Renesans\Auth`

- Реализует: `Renesans\Auth\GuardInterface`

**Methods**

- `public function __construct(Renesans\Auth\RememberMeManager $rememberMe, Renesans\Auth\SessionGuard $sessionGuard, string $contextGuard = 'session')`
- `public function authenticate(Psr\Http\Message\ServerRequestInterface $request): ?Renesans\Auth\UserInterface`
- `public function authenticateResult(Psr\Http\Message\ServerRequestInterface $request): Renesans\Auth\RememberAuthenticationResult`
- `public function contextGuard(): string`
- `public function login(Psr\Http\Message\ServerRequestInterface $request, Renesans\Auth\UserInterface $user): void`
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
- `public function issueCookie(Renesans\Auth\UserInterface $user): Renesans\Cookie\Cookie`
- `public function login(Psr\Http\Message\ServerRequestInterface $request, Renesans\Auth\UserInterface $user): Renesans\Cookie\Cookie`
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

## `Renesans\Auth\RememberTokenStoreInterface`

**interface** · namespace `Renesans\Auth`

**Methods**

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
- `public function authenticate(Psr\Http\Message\ServerRequestInterface $request): ?Renesans\Auth\UserInterface`
- `public function id(Psr\Http\Message\ServerRequestInterface $request): ?string`
- `public function login(Psr\Http\Message\ServerRequestInterface $request, Renesans\Auth\UserInterface $user): void`
- `public function logout(Psr\Http\Message\ServerRequestInterface $request): void`
- `public function sessionKey(): string`

## `Renesans\Auth\UserInterface`

**interface** · namespace `Renesans\Auth`

**Methods**

- `public function getAuthIdentifier(): string`
- `public function getAuthPassword(): ?string`
- `public function getPermissions(): array`
- `public function getRoles(): array`
- `public function withPassword(string $passwordHash): static`

## `Renesans\Auth\UserProviderInterface`

**interface** · namespace `Renesans\Auth`

**Methods**

- `public function retrieveByCredentials(array $credentials): ?Renesans\Auth\UserInterface`
- `public function retrieveById(string $id): ?Renesans\Auth\UserInterface`
- `public function updatePassword(Renesans\Auth\UserInterface $user, string $newPasswordHash): void`

