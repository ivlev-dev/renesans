<?php

declare(strict_types=1);

namespace Renesans\Auth\Rbac;

use Renesans\Auth\Contracts\UserInterface;

final class AccessControl
{
    private const int MAX_CACHE_ENTRIES = 1024;

    /**
     * @var array<string, list<string>>
     */
    private array $effectiveRoleCache = [];

    /**
     * @var array<string, list<string>>
     */
    private array $effectivePermissionCache = [];

    private ?int $cacheRevision = null;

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
        $this->cacheRevision = null;
    }

    /**
     * @param list<string> $roles
     * @return list<string>
     */
    public function effectiveRoles(array $roles): array
    {
        $revision = $this->syncRevision();

        return $this->effectiveRolesForRevision($roles, $revision);
    }

    /**
     * @param list<string> $roles
     * @param list<string> $directPermissions
     * @return list<string>
     */
    public function effectivePermissions(array $roles, array $directPermissions = []): array
    {
        $revision = $this->syncRevision();
        $key = $this->cacheKeyFor($revision, $roles, $directPermissions);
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

        foreach ($this->effectiveRolesForRevision($roles, $revision) as $role) {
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
        $this->putCache($this->effectivePermissionCache, $key, $effective);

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
     * @return list<string>
     */
    private function effectiveRolesForRevision(array $roles, int $revision): array
    {
        $key = $this->cacheKeyFor($revision, $roles);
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
        $this->putCache($this->effectiveRoleCache, $key, $effective);

        return $effective;
    }

    private function syncRevision(): int
    {
        $revision = $this->registry instanceof RevisionAwareAccessControlRegistryInterface
            ? $this->registry->revision()
            : 0;

        if ($this->cacheRevision !== null && $this->cacheRevision !== $revision) {
            $this->effectiveRoleCache = [];
            $this->effectivePermissionCache = [];
        }

        $this->cacheRevision = $revision;

        return $revision;
    }

    /**
     * @param array<string, list<string>> $cache
     * @param list<string> $value
     */
    private function putCache(array &$cache, string $key, array $value): void
    {
        if (!isset($cache[$key]) && count($cache) >= self::MAX_CACHE_ENTRIES) {
            unset($cache[array_key_first($cache)]);
        }

        $cache[$key] = $value;
    }

    /**
     * @param list<string> $roles
     * @param list<string> $directPermissions
     */
    private function cacheKeyFor(int $revision, array $roles, array $directPermissions = []): string
    {
        $sortedRoles = $roles;
        sort($sortedRoles, SORT_STRING);
        $sortedPermissions = $directPermissions;
        sort($sortedPermissions, SORT_STRING);

        return $revision . "\x1f" . implode("\x1e", $sortedRoles) . "\x1f" . implode("\x1e", $sortedPermissions);
    }
}
