<?php

declare(strict_types=1);

namespace Renesans\Testing;

use Renesans\Auth\GenericUser;
use Renesans\Auth\InMemoryUserProvider;
use Renesans\Password\PasswordHasher;
use Renesans\Password\PasswordHasherOptions;

final class UserFactory
{
    private readonly PasswordHasher $hasher;

    public function __construct(?PasswordHasher $hasher = null)
    {
        $this->hasher = $hasher ?? new PasswordHasher(new PasswordHasherOptions(
            memoryCost: 1024,
            timeCost: 1,
            threads: 1,
            bcryptCost: 4,
        ));
    }

    public function hasher(): PasswordHasher
    {
        return $this->hasher;
    }

    public function hash(string $password): string
    {
        return $this->hasher->hash($password);
    }

    /**
     * @param list<string> $roles
     * @param list<string> $permissions
     * @param array<string, mixed> $attributes
     */
    public function create(
        string $id = 'user-1',
        ?string $password = 'password',
        array $roles = ['user'],
        array $permissions = [],
        array $attributes = [],
    ): GenericUser {
        $hash = $password === null ? null : $this->hasher->hash($password);

        return new GenericUser($id, $hash, $roles, $permissions, $attributes);
    }

    /**
     * @param list<string> $roles
     * @param list<string> $permissions
     * @param array<string, mixed> $attributes
     */
    public function createForEmail(
        string $email,
        ?string $id = null,
        ?string $password = 'password',
        array $roles = ['user'],
        array $permissions = [],
        array $attributes = [],
    ): GenericUser {
        $resolvedId = $id ?? 'user-' . substr(hash('sha256', strtolower(trim($email))), 0, 12);
        $attributes['email'] = $attributes['email'] ?? $email;

        return $this->create($resolvedId, $password, $roles, $permissions, $attributes);
    }

    /**
     * @param array<string, string> $credentials
     */
    public function register(
        InMemoryUserProvider $provider,
        GenericUser $user,
        array $credentials = [],
    ): GenericUser {
        if ($credentials === [] && $user->getEmail() !== null) {
            $credentials = ['email' => $user->getEmail()];
        }

        $provider->add($user, $credentials);

        return $user;
    }
}
