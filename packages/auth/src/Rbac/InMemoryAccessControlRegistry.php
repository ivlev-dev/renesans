<?php

declare(strict_types=1);

namespace Renesans\Auth\Rbac;

use Closure;
use InvalidArgumentException;
use Renesans\Auth\Audit\AuditAction;
use Renesans\Auth\Audit\AuditLogInterface;
use Renesans\Auth\Audit\AuditTrail;

final class InMemoryAccessControlRegistry implements MutableAccessControlRegistryInterface, RevisionAwareAccessControlRegistryInterface
{
    /**
     * @var array<string, list<string>>
     */
    private array $parents = [];

    /**
     * @var array<string, list<string>>
     */
    private array $rolePermissions = [];

    /**
     * @var array<string, list<string>>
     */
    private array $implications = [];

    private int $revision = 0;

    private readonly AuditTrail $audit;

    /**
     * @param array<array-key, mixed> $config
     * @param Closure(): int|null $clock
     */
    public function __construct(
        array $config = [],
        AuditLogInterface|AuditTrail|null $audit = null,
        ?Closure $clock = null,
    ) {
        $this->audit = AuditTrail::resolve($audit, $clock);
        $this->loadConfig($config);
    }

    /**
     * @param array<array-key, mixed> $config
     */
    public static function fromConfig(array $config, AuditLogInterface|AuditTrail|null $audit = null, ?Closure $clock = null): self
    {
        return new self($config, $audit, $clock);
    }

    public function roles(): array
    {
        return array_keys($this->parents);
    }

    public function hasRole(string $role): bool
    {
        return array_key_exists($role, $this->parents);
    }

    public function parentsOf(string $role): array
    {
        return $this->parents[$role] ?? [];
    }

    public function permissionsOf(string $role): array
    {
        return $this->rolePermissions[$role] ?? [];
    }

    public function implicationsOf(string $permission): array
    {
        return $this->implications[$permission] ?? [];
    }

    public function permissions(): array
    {
        $permissions = [];

        foreach ($this->rolePermissions as $rolePermissionList) {
            foreach ($rolePermissionList as $permission) {
                $permissions[$permission] = true;
            }
        }

        foreach ($this->implications as $permission => $impliedList) {
            $permissions[$permission] = true;

            foreach ($impliedList as $implied) {
                $permissions[$implied] = true;
            }
        }

        $list = array_map('strval', array_keys($permissions));
        sort($list, SORT_STRING);

        return $list;
    }

    public function addRole(string $role, array $parents = [], array $permissions = []): void
    {
        $role = self::assertName($role, 'Role');

        if (isset($this->parents[$role])) {
            throw new InvalidArgumentException(sprintf('Role "%s" is already defined.', $role));
        }

        $normalizedParents = self::normalizeList($parents, 'Role parents');
        $normalizedPermissions = self::normalizeList($permissions, 'Role permissions');

        foreach ($normalizedParents as $parent) {
            if ($parent === $role) {
                throw new InvalidArgumentException(sprintf('Role "%s" cannot inherit itself.', $role));
            }

            if (!isset($this->parents[$parent])) {
                throw new InvalidArgumentException(sprintf('Unknown parent role "%s" for role "%s".', $parent, $role));
            }
        }

        $this->parents[$role] = $normalizedParents;
        $this->rolePermissions[$role] = $normalizedPermissions;
        $this->touch();
        $this->audit->record(
            AuditAction::RBAC_ROLE_ADDED,
            resource: 'role:' . $role,
            metadata: ['role' => $role, 'parents' => $normalizedParents, 'permissions' => $normalizedPermissions],
        );
    }

    public function removeRole(string $role): void
    {
        $role = self::assertName($role, 'Role');

        if (!isset($this->parents[$role])) {
            throw new InvalidArgumentException(sprintf('Unknown role "%s".', $role));
        }

        unset($this->parents[$role], $this->rolePermissions[$role]);

        foreach ($this->parents as $child => $parents) {
            $filtered = array_values(array_filter(
                $parents,
                static fn (string $parent): bool => $parent !== $role,
            ));
            $this->parents[$child] = $filtered;
        }

        $this->touch();
        $this->audit->record(
            AuditAction::RBAC_ROLE_REMOVED,
            resource: 'role:' . $role,
            metadata: ['role' => $role],
        );
    }

    public function setRoleParents(string $role, array $parents): void
    {
        $role = self::assertName($role, 'Role');
        $this->assertRoleExists($role);
        $normalizedParents = self::normalizeList($parents, 'Role parents');

        foreach ($normalizedParents as $parent) {
            if ($parent === $role) {
                throw new InvalidArgumentException(sprintf('Role "%s" cannot inherit itself.', $role));
            }

            if (!isset($this->parents[$parent])) {
                throw new InvalidArgumentException(sprintf('Unknown parent role "%s" for role "%s".', $parent, $role));
            }
        }

        if ($this->wouldCreateRoleCycle($role, $normalizedParents)) {
            throw new InvalidArgumentException(sprintf('Role hierarchy cycle detected while updating role "%s".', $role));
        }

        $this->parents[$role] = $normalizedParents;
        $this->touch();
        $this->audit->record(
            AuditAction::RBAC_ROLE_PARENTS_UPDATED,
            resource: 'role:' . $role,
            metadata: ['role' => $role, 'parents' => $normalizedParents],
        );
    }

    public function setRolePermissions(string $role, array $permissions): void
    {
        $role = self::assertName($role, 'Role');
        $this->assertRoleExists($role);
        $normalizedPermissions = self::normalizeList($permissions, 'Role permissions');

        $this->rolePermissions[$role] = $normalizedPermissions;
        $this->touch();
        $this->audit->record(
            AuditAction::RBAC_ROLE_PERMISSIONS_UPDATED,
            resource: 'role:' . $role,
            metadata: ['role' => $role, 'permissions' => $normalizedPermissions],
        );
    }

    public function grantRolePermission(string $role, string $permission): void
    {
        $role = self::assertName($role, 'Role');
        $permission = self::assertName($permission, 'Permission');
        $this->assertRoleExists($role);
        $current = $this->rolePermissions[$role] ?? [];

        if (in_array($permission, $current, true)) {
            return;
        }

        $current[] = $permission;
        $this->rolePermissions[$role] = $current;
        $this->touch();
        $this->audit->record(
            AuditAction::RBAC_ROLE_PERMISSION_GRANTED,
            resource: 'role:' . $role,
            metadata: ['role' => $role, 'permission' => $permission],
        );
    }

    public function revokeRolePermission(string $role, string $permission): void
    {
        $role = self::assertName($role, 'Role');
        $permission = self::assertName($permission, 'Permission');
        $this->assertRoleExists($role);
        $current = $this->rolePermissions[$role] ?? [];

        $filtered = array_values(array_filter(
            $current,
            static fn (string $value): bool => $value !== $permission,
        ));

        if ($filtered === $current) {
            return;
        }

        $this->rolePermissions[$role] = $filtered;
        $this->touch();
        $this->audit->record(
            AuditAction::RBAC_ROLE_PERMISSION_REVOKED,
            resource: 'role:' . $role,
            metadata: ['role' => $role, 'permission' => $permission],
        );
    }

    public function setPermissionImplications(string $permission, array $implies): void
    {
        $permission = self::assertName($permission, 'Permission');
        $normalized = self::normalizeList($implies, 'Permission implications');

        if ($this->wouldCreatePermissionCycle($permission, $normalized)) {
            throw new InvalidArgumentException(sprintf('Permission hierarchy cycle detected for "%s".', $permission));
        }

        $this->implications[$permission] = $normalized;
        $this->touch();
        $this->audit->record(
            AuditAction::RBAC_PERMISSION_IMPLICATIONS_UPDATED,
            resource: 'permission:' . $permission,
            metadata: ['permission' => $permission, 'implies' => $normalized],
        );
    }

    public function invalidateCache(): void
    {
        $this->touch();
    }

    public function revision(): int
    {
        return $this->revision;
    }

    private function touch(): void
    {
        ++$this->revision;
    }

    /**
     * @param array<array-key, mixed> $config
     */
    private function loadConfig(array $config): void
    {
        foreach ($config as $key => $value) {
            if ($key !== 'roles' && $key !== 'permissions') {
                throw new InvalidArgumentException(sprintf('Unknown access control config key "%s".', (string) $key));
            }

            if (!is_array($value)) {
                throw new InvalidArgumentException(sprintf('Access control config "%s" must be an array.', $key));
            }
        }

        $roles = $config['roles'] ?? [];
        $permissions = $config['permissions'] ?? [];

        $pendingParents = [];

        foreach ($roles as $role => $definition) {
            $roleName = self::assertName(is_string($role) ? $role : '', 'Role');

            if (!is_array($definition)) {
                throw new InvalidArgumentException(sprintf('Role "%s" definition must be an array.', $roleName));
            }

            $parents = $definition['parents'] ?? $definition['inherits'] ?? [];
            $granted = $definition['permissions'] ?? [];

            if (!is_array($parents) || !is_array($granted)) {
                throw new InvalidArgumentException(sprintf('Role "%s" parents and permissions must be arrays.', $roleName));
            }

            $this->parents[$roleName] = [];
            $this->rolePermissions[$roleName] = self::normalizeList($granted, 'Role permissions');
            $pendingParents[$roleName] = self::normalizeList($parents, 'Role parents');
        }

        foreach ($pendingParents as $roleName => $parents) {
            foreach ($parents as $parent) {
                if ($parent === $roleName) {
                    throw new InvalidArgumentException(sprintf('Role "%s" cannot inherit itself.', $roleName));
                }

                if (!isset($this->parents[$parent])) {
                    throw new InvalidArgumentException(sprintf('Unknown parent role "%s" for role "%s".', $parent, $roleName));
                }
            }

            if ($this->wouldCreateRoleCycle($roleName, $parents)) {
                throw new InvalidArgumentException(sprintf('Role hierarchy cycle detected for role "%s".', $roleName));
            }

            $this->parents[$roleName] = $parents;
        }

        $pendingImplications = [];

        foreach ($permissions as $permission => $implies) {
            $permissionName = self::assertName(is_string($permission) ? $permission : '', 'Permission');

            if (!is_array($implies)) {
                throw new InvalidArgumentException(sprintf('Permission "%s" implications must be an array.', $permissionName));
            }

            $pendingImplications[$permissionName] = self::normalizeList($implies, 'Permission implications');
        }

        foreach ($pendingImplications as $permission => $implies) {
            if ($this->wouldCreatePermissionCycle($permission, $implies, $pendingImplications)) {
                throw new InvalidArgumentException(sprintf('Permission hierarchy cycle detected for "%s".', $permission));
            }
        }

        $this->implications = $pendingImplications;
        $this->touch();
    }

    private function assertRoleExists(string $role): void
    {
        if (!isset($this->parents[$role])) {
            throw new InvalidArgumentException(sprintf('Unknown role "%s".', $role));
        }
    }

    /**
     * @param list<string> $candidateParents
     */
    private function wouldCreateRoleCycle(string $role, array $candidateParents): bool
    {
        $map = $this->parents;
        $map[$role] = $candidateParents;

        return $this->reachesRole($role, $candidateParents, $map, []);
    }

    /**
     * @param list<string> $startParents
     * @param array<string, list<string>> $map
     * @param array<string, bool> $visited
     */
    private function reachesRole(string $target, array $startParents, array $map, array $visited): bool
    {
        foreach ($startParents as $parent) {
            if ($parent === $target) {
                return true;
            }

            if (isset($visited[$parent])) {
                continue;
            }

            $visited[$parent] = true;

            if ($this->reachesRole($target, $map[$parent] ?? [], $map, $visited)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string> $candidateImplies
     * @param array<string, list<string>>|null $map
     */
    private function wouldCreatePermissionCycle(string $permission, array $candidateImplies, ?array $map = null): bool
    {
        $graph = $map ?? $this->implications;
        $graph[$permission] = $candidateImplies;

        foreach ($candidateImplies as $implied) {
            if ($implied === $permission) {
                return true;
            }

            if ($this->reachesPermission($permission, $implied, $graph, [])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, list<string>> $graph
     * @param array<string, bool> $visited
     */
    private function reachesPermission(string $target, string $current, array $graph, array $visited): bool
    {
        if (isset($visited[$current])) {
            return false;
        }

        $visited[$current] = true;

        foreach ($graph[$current] ?? [] as $next) {
            if ($next === $target || $this->reachesPermission($target, $next, $graph, $visited)) {
                return true;
            }
        }

        return false;
    }

    private static function assertName(string $value, string $label): string
    {
        if (trim($value) === '' || str_contains($value, "\0")) {
            throw new InvalidArgumentException(sprintf('%s must be a non-empty string without null bytes.', $label));
        }

        return $value;
    }

    /**
     * @param array<array-key, mixed> $values
     * @return list<string>
     */
    private static function normalizeList(array $values, string $label): array
    {
        if (!array_is_list($values)) {
            throw new InvalidArgumentException(sprintf('%s must be a list of strings.', $label));
        }

        $normalized = [];

        foreach ($values as $value) {
            if (!is_string($value)) {
                throw new InvalidArgumentException(sprintf('%s must contain only strings.', $label));
            }

            $value = self::assertName($value, $label);

            if (!in_array($value, $normalized, true)) {
                $normalized[] = $value;
            }
        }

        return $normalized;
    }
}
