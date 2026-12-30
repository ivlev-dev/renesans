<?php

declare(strict_types=1);

namespace Renesans\Auth\Rbac;

use Closure;
use Renesans\Auth\Contracts\AuthorizationException;
use Renesans\Auth\Contracts\UserInterface;

final class Gate
{
    /**
     * @var array<string, Closure>
     */
    private array $abilities = [];

    /**
     * @var array<string, object>
     */
    private array $policies = [];

    private ?AccessControl $accessControl = null;

    public function __construct(AccessControlRegistryInterface|AccessControl|null $accessControl = null)
    {
        if ($accessControl !== null) {
            $this->useAccessControl($accessControl);
        }
    }

    public function useAccessControl(AccessControlRegistryInterface|AccessControl|null $accessControl): self
    {
        $this->accessControl = match (true) {
            $accessControl === null => null,
            $accessControl instanceof AccessControl => $accessControl,
            default => new AccessControl($accessControl),
        };

        return $this;
    }

    public function accessControl(): ?AccessControl
    {
        return $this->accessControl;
    }

    public function define(string $ability, callable $callback): self
    {
        if ($ability === '') {
            throw new \InvalidArgumentException('Ability name must not be empty.');
        }

        $this->abilities[$ability] = Closure::fromCallable($callback);

        return $this;
    }

    public function policy(string $modelClass, object|callable $policy): self
    {
        $normalized = self::normalizeClass($modelClass);

        if ($normalized === '') {
            throw new \InvalidArgumentException('Policy model class must not be empty.');
        }

        if (is_object($policy)) {
            $this->policies[$normalized] = $policy;
        } else {
            $this->policies[$normalized] = Closure::fromCallable($policy);
        }

        return $this;
    }

    public function allows(?UserInterface $user, string $ability, mixed ...$arguments): bool
    {
        return $this->allowsWithPermissions($user, null, $ability, ...$arguments);
    }

    /**
     * @param list<string>|null $apiTokenPermissions
     */
    public function allowsWithPermissions(?UserInterface $user, ?array $apiTokenPermissions, string $ability, mixed ...$arguments): bool
    {
        if ($user === null) {
            return false;
        }

        if ($ability === '') {
            return false;
        }

        if (!$this->tokenPermissionsAllow($apiTokenPermissions, $ability)) {
            return false;
        }

        $abilityCallback = $this->abilities[$ability] ?? null;

        if ($abilityCallback !== null) {
            return (bool) $abilityCallback($user, ...$arguments);
        }

        $model = $arguments[0] ?? null;

        if (is_object($model)) {
            $policy = $this->findPolicy($model);

            if ($policy !== null) {
                if ($policy instanceof Closure) {
                    return (bool) $policy($user, $ability, ...$arguments);
                }

                $method = [$policy, $ability];

                if (is_callable($method)) {
                    return (bool) $policy->{$ability}($user, ...$arguments);
                }

                if (is_callable($policy)) {
                    return (bool) Closure::fromCallable($policy)($user, $ability, ...$arguments);
                }

                return false;
            }
        }

        return $this->allowsPermission($user, $ability);
    }

    public function allowsRole(?UserInterface $user, string $role): bool
    {
        if ($user === null || $role === '') {
            return false;
        }

        if ($this->accessControl !== null) {
            return $this->accessControl->allowsRoleForUser($user, $role);
        }

        return in_array($role, $user->getRoles(), true);
    }

    public function allowsPermission(?UserInterface $user, string $permission): bool
    {
        if ($user === null || $permission === '') {
            return false;
        }

        if ($this->accessControl !== null) {
            return $this->accessControl->allowsPermissionForUser($user, $permission);
        }

        foreach ($user->getPermissions() as $userPermission) {
            if ($userPermission === $permission || $userPermission === '*') {
                return true;
            }
        }

        return false;
    }

    public function denies(?UserInterface $user, string $ability, mixed ...$arguments): bool
    {
        return !$this->allows($user, $ability, ...$arguments);
    }

    public function authorize(?UserInterface $user, string $ability, mixed ...$arguments): void
    {
        if (!$this->allows($user, $ability, ...$arguments)) {
            throw new AuthorizationException($ability, $user);
        }
    }

    /**
     * @param list<string>|null $apiTokenPermissions
     */
    public function authorizeWithPermissions(?UserInterface $user, ?array $apiTokenPermissions, string $ability, mixed ...$arguments): void
    {
        if (!$this->allowsWithPermissions($user, $apiTokenPermissions, $ability, ...$arguments)) {
            throw new AuthorizationException($ability, $user);
        }
    }

    /**
     * An API token with an empty permission list is denied every ability.
     * Only a null permission list (non-token authentication) means unrestricted.
     *
     * @param list<string>|null $apiTokenPermissions
     */
    private function tokenPermissionsAllow(?array $apiTokenPermissions, string $ability): bool
    {
        if ($apiTokenPermissions === null) {
            return true;
        }

        if ($apiTokenPermissions === []) {
            return false;
        }

        if (in_array('*', $apiTokenPermissions, true)) {
            return true;
        }

        return in_array($ability, $apiTokenPermissions, true);
    }

    private function findPolicy(object $model): ?object
    {
        $class = $model::class;
        $normalized = self::normalizeClass($class);

        if (isset($this->policies[$normalized])) {
            return $this->policies[$normalized];
        }

        foreach (class_parents($model) as $parent) {
            $normalized = self::normalizeClass($parent);

            if (isset($this->policies[$normalized])) {
                return $this->policies[$normalized];
            }
        }

        foreach (class_implements($model) as $interface) {
            $normalized = self::normalizeClass($interface);

            if (isset($this->policies[$normalized])) {
                return $this->policies[$normalized];
            }
        }

        return null;
    }

    private static function normalizeClass(string $class): string
    {
        return ltrim(trim($class), '\\');
    }
}
