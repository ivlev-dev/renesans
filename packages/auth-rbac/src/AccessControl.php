<?php

declare(strict_types=1);

namespace Renesans\Auth\Rbac;

use Renesans\Auth\Contracts\UserInterface;

final class AccessControl
{
    /**
     * @var array<string, list<string>>
     */
    private array $effectiveRoleCache = [];

    /**
     * @var array<string, list<string>>
     */
    private array $effectivePermissionCache = [];

    public function __construct(private readonly AccessControlRegistryInterface $registry)
    {
    }

    public function registry(): AccessControlRegistryInterface
    {
        return $this->registry;
    }

    public function invalidateCache(): void
    {
        $this->effectiveRoleCache = [];
        $this->effectivePermissionCache = [];
    }

    /**
     * @param list<string> $roles
     * @return list<string>
     */
    public function effectiveRoles(array $roles): array
    {
        $key = $this->cacheKey($roles);
        $cached = $this->effectiveRoleCache[$key] ?? null;

        if ($cached !== null) {
            return $cached;
        }

        $resolved = [];
        $queue = $roles;

        for ($index = 0; $index < count($queue); ++$index) {
            $role = $queue[$index];

            if ($role === '' || isset($resolved[$role])) {
                continue;
            }

            $resolved[$role] = true;

            foreach ($this->registry->parentsOf($role) as $parent) {
                if (!isset($resolved[$parent])) {
                    $queue[] = $parent;
                }
            }
        }

        $effective = array_keys($resolved);
        $this->effectiveRoleCache[$key] = $effective;

        return $effective;
    }

    /**
     * @param list<string> $roles
     * @param list<string> $directPermissions
     * @return list<string>
     */
    public function effectivePermissions(array $roles, array $directPermissions = []): array
    {
        $key = $this->cacheKey($roles, $directPermissions);
        $cached = $this->effectivePermissionCache[$key] ?? null;

        if ($cached !== null) {
            return $cached;
        }

        $granted = [];
        $queue = [];

        foreach ($directPermissions as $permission) {
            if ($permission !== '' && !isset($granted[$permission])) {
                $granted[$permission] = true;
                $queue[] = $permission;
            }
        }

        foreach ($this->effectiveRoles($roles) as $role) {
            foreach ($this->registry->permissionsOf($role) as $permission) {
                if ($permission !== '' && !isset($granted[$permission])) {
                    $granted[$permission] = true;
                    $queue[] = $permission;
                }
            }
        }

        for ($index = 0; $index < count($queue); ++$index) {
            $permission = $queue[$index];

            foreach ($this->registry->implicationsOf($permission) as $implied) {
                if ($implied !== '' && !isset($granted[$implied])) {
                    $granted[$implied] = true;
                    $queue[] = $implied;
                }
            }
        }

        $effective = array_keys($granted);
        $this->effectivePermissionCache[$key] = $effective;

        return $effective;
    }

    /**
     * @param list<string> $roles
     */
    public function allowsRole(array $roles, string $role): bool
    {
        if ($role === '') {
            return false;
        }

        return in_array($role, $this->effectiveRoles($roles), true);
    }

    /**
     * @param list<string> $roles
     * @param list<string> $directPermissions
     */
    public function allowsPermission(array $roles, array $directPermissions, string $permission): bool
    {
        if ($permission === '') {
            return false;
        }

        foreach ($this->effectivePermissions($roles, $directPermissions) as $granted) {
            if (PermissionMatcher::matches($granted, $permission)) {
                return true;
            }
        }

        return false;
    }

    public function allowsRoleForUser(UserInterface $user, string $role): bool
    {
        return $this->allowsRole($user->getRoles(), $role);
    }

    public function allowsPermissionForUser(UserInterface $user, string $permission): bool
    {
        return $this->allowsPermission($user->getRoles(), $user->getPermissions(), $permission);
    }

    /**
     * @param list<string> $roles
     * @param list<string> $directPermissions
     */
    private function cacheKey(array $roles, array $directPermissions = []): string
    {
        $revision = $this->registry instanceof RevisionAwareAccessControlRegistryInterface
            ? $this->registry->revision()
            : 0;
        $sortedRoles = $roles;
        sort($sortedRoles, SORT_STRING);
        $sortedPermissions = $directPermissions;
        sort($sortedPermissions, SORT_STRING);

        return $revision . "\x1f" . implode("\x1e", $sortedRoles) . "\x1f" . implode("\x1e", $sortedPermissions);
    }
}
