<?php

declare(strict_types=1);

namespace Renesans\Auth\Rbac;

interface AccessControlRegistryInterface
{
    /**
     * @return list<string>
     */
    public function roles(): array;

    public function hasRole(string $role): bool;

    /**
     * @return list<string>
     */
    public function parentsOf(string $role): array;

    /**
     * @return list<string>
     */
    public function permissionsOf(string $role): array;

    /**
     * @return list<string>
     */
    public function implicationsOf(string $permission): array;

    /**
     * @return list<string>
     */
    public function permissions(): array;
}
