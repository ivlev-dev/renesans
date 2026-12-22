# Пакет `renesans/auth-rbac`

> Сгенерировано `scripts/generate-api-reference.php`. Не редактируйте вручную.

[← API Reference](index.md)

Namespace: `Renesans\Auth\Rbac`. Публичных типов: 11.

## `Renesans\Auth\Rbac\AccessControl`

**final class** · namespace `Renesans\Auth\Rbac`

**Methods**

- `public function __construct(Renesans\Auth\Rbac\AccessControlRegistryInterface $registry)`
- `public function allowsPermission(array $roles, array $directPermissions, string $permission): bool`
- `public function allowsPermissionForUser(Renesans\Auth\Contracts\UserInterface $user, string $permission): bool`
- `public function allowsRole(array $roles, string $role): bool`
- `public function allowsRoleForUser(Renesans\Auth\Contracts\UserInterface $user, string $role): bool`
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

## `Renesans\Auth\Rbac\Gate`

**final class** · namespace `Renesans\Auth\Rbac`

**Methods**

- `public function __construct(Renesans\Auth\Rbac\AccessControlRegistryInterface|Renesans\Auth\Rbac\AccessControl|null $accessControl = null)`
- `public function accessControl(): ?Renesans\Auth\Rbac\AccessControl`
- `public function allows(?Renesans\Auth\Contracts\UserInterface $user, string $ability, mixed ...$arguments): bool`
- `public function allowsPermission(?Renesans\Auth\Contracts\UserInterface $user, string $permission): bool`
- `public function allowsRole(?Renesans\Auth\Contracts\UserInterface $user, string $role): bool`
- `public function allowsWithPermissions(?Renesans\Auth\Contracts\UserInterface $user, ?array $apiTokenPermissions, string $ability, mixed ...$arguments): bool`
- `public function authorize(?Renesans\Auth\Contracts\UserInterface $user, string $ability, mixed ...$arguments): void`
- `public function authorizeWithPermissions(?Renesans\Auth\Contracts\UserInterface $user, ?array $apiTokenPermissions, string $ability, mixed ...$arguments): void`
- `public function define(string $ability, callable $callback): Renesans\Auth\Rbac\Gate`
- `public function denies(?Renesans\Auth\Contracts\UserInterface $user, string $ability, mixed ...$arguments): bool`
- `public function policy(string $modelClass, callable|object $policy): Renesans\Auth\Rbac\Gate`
- `public function useAccessControl(Renesans\Auth\Rbac\AccessControlRegistryInterface|Renesans\Auth\Rbac\AccessControl|null $accessControl): Renesans\Auth\Rbac\Gate`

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

