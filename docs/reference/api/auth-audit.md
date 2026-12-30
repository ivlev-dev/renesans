# Пакет `renesans/auth-audit`

> Сгенерировано `scripts/generate-api-reference.php`. Не редактируйте вручную.

[← API Reference](index.md)

Namespace: `Renesans\Auth\Audit`. Публичных типов: 12.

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
- `public const string EMAIL_VERIFICATION_COMPLETED = 'email_verification.completed'`
- `public const string EMAIL_VERIFICATION_FAILED = 'email_verification.failed'`
- `public const string EMAIL_VERIFICATION_REQUESTED = 'email_verification.requested'`
- `public const string PASSWORD_CHANGED = 'password.changed'`
- `public const string PASSWORD_RESET_COMPLETED = 'password.reset.completed'`
- `public const string PASSWORD_RESET_FAILED = 'password.reset.failed'`
- `public const string PASSWORD_RESET_REQUESTED = 'password.reset.requested'`
- `public const string RBAC_PERMISSION_CREATED = 'rbac.permission.created'`
- `public const string RBAC_PERMISSION_DELETED = 'rbac.permission.deleted'`
- `public const string RBAC_PERMISSION_IMPLICATIONS_UPDATED = 'rbac.permission.implications_updated'`
- `public const string RBAC_ROLE_ADDED = 'rbac.role.added'`
- `public const string RBAC_ROLE_PARENTS_UPDATED = 'rbac.role.parents_updated'`
- `public const string RBAC_ROLE_PERMISSIONS_UPDATED = 'rbac.role.permissions_updated'`
- `public const string RBAC_ROLE_PERMISSION_GRANTED = 'rbac.role.permission_granted'`
- `public const string RBAC_ROLE_PERMISSION_REVOKED = 'rbac.role.permission_revoked'`
- `public const string RBAC_ROLE_REMOVED = 'rbac.role.removed'`
- `public const string RBAC_USER_ROLE_ASSIGNED = 'rbac.user_role.assigned'`
- `public const string RBAC_USER_ROLE_REVOKED = 'rbac.user_role.revoked'`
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

- `public function __construct(Renesans\Auth\Audit\AuditLogInterface $log = new \Renesans\Auth\Audit\NullAuditLog(...), ?Closure $clock = null, ?Renesans\Security\ClientIpResolver $ipResolver = null)`
- `public function hasLog(): bool`
- `public function log(): Renesans\Auth\Audit\AuditLogInterface`
- `public function now(): int`
- `public function record(string $action, string $outcome = Renesans\Auth\Audit\AuditOutcome::SUCCESS, ?string $actorId = null, string $actorType = Renesans\Auth\Audit\AuditAction::ACTOR_SYSTEM, ?Psr\Http\Message\ServerRequestInterface $request = null, ?string $resource = null, array $metadata = []): Renesans\Auth\Audit\AuditEvent`
- `public static function resolve(Renesans\Auth\Audit\AuditLogInterface|Renesans\Auth\Audit\AuditTrail|null $audit, ?Closure $clock = null, ?Renesans\Security\ClientIpResolver $ipResolver = null): Renesans\Auth\Audit\AuditTrail`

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

