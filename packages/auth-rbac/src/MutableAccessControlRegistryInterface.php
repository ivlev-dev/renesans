<?php

declare(strict_types=1);

namespace Renesans\Auth\Rbac;

interface MutableAccessControlRegistryInterface extends AccessControlRegistryInterface
{
    /**
     * @param list<string> $parents
     * @param list<string> $permissions
     */
    public function addRole(string $role, array $parents = [], array $permissions = []): void;

    public function removeRole(string $role): void;

    /**
     * @param list<string> $parents
     */
    public function setRoleParents(string $role, array $parents): void;

    /**
     * @param list<string> $permissions
     */
    public function setRolePermissions(string $role, array $permissions): void;

    public function grantRolePermission(string $role, string $permission): void;

    public function revokeRolePermission(string $role, string $permission): void;

    /**
     * @param list<string> $implies
     */
    public function setPermissionImplications(string $permission, array $implies): void;

    public function invalidateCache(): void;
}
