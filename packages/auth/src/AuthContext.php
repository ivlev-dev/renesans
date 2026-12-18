<?php

declare(strict_types=1);

namespace Renesans\Auth;

use InvalidArgumentException;

final readonly class AuthContext
{
    /**
     * @param list<string>|null $apiTokenPermissions
     */
    public function __construct(
        public ?UserInterface $user,
        public string $guard,
        public Gate $gate,
        public bool $viaRemember = false,
        public ?array $apiTokenPermissions = null,
    ) {
        if ($guard === '') {
            throw new InvalidArgumentException('Guard name must not be empty.');
        }

        if ($apiTokenPermissions !== null && in_array('', $apiTokenPermissions, true)) {
            throw new InvalidArgumentException('API token permissions must contain only non-empty strings.');
        }
    }

    public function isAuthenticated(): bool
    {
        return $this->user !== null;
    }

    public function isApiToken(): bool
    {
        return $this->guard === 'api';
    }

    public function user(): ?UserInterface
    {
        return $this->user;
    }

    public function id(): ?string
    {
        return $this->user?->getAuthIdentifier();
    }

    public function guard(): string
    {
        return $this->guard;
    }

    public function viaRemember(): bool
    {
        return $this->viaRemember;
    }

    /**
     * @return list<string>|null
     */
    public function apiTokenPermissions(): ?array
    {
        return $this->apiTokenPermissions;
    }

    public function hasRole(string $role): bool
    {
        if ($this->user === null) {
            return false;
        }

        foreach ($this->user->getRoles() as $userRole) {
            if ($userRole === $role) {
                return true;
            }
        }

        return false;
    }

    public function hasPermission(string $permission): bool
    {
        if ($this->user === null || $permission === '') {
            return false;
        }

        if (!$this->tokenPermissionsAllow($permission)) {
            return false;
        }

        foreach ($this->user->getPermissions() as $userPermission) {
            if ($userPermission === $permission || $userPermission === '*') {
                return true;
            }
        }

        return false;
    }

    public function can(string $ability, mixed ...$arguments): bool
    {
        return $this->gate->allowsWithPermissions($this->user, $this->apiTokenPermissions, $ability, ...$arguments);
    }

    public function cannot(string $ability, mixed ...$arguments): bool
    {
        return !$this->can($ability, ...$arguments);
    }

    public function authorize(string $ability, mixed ...$arguments): void
    {
        $this->gate->authorizeWithPermissions($this->user, $this->apiTokenPermissions, $ability, ...$arguments);
    }

    private function tokenPermissionsAllow(string $ability): bool
    {
        if ($this->apiTokenPermissions === null || $this->apiTokenPermissions === []) {
            return true;
        }

        if (in_array('*', $this->apiTokenPermissions, true)) {
            return true;
        }

        return in_array($ability, $this->apiTokenPermissions, true);
    }
}
