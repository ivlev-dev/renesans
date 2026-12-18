<?php

declare(strict_types=1);

namespace Renesans\Testing;

use Renesans\Auth\GenericUser;

final class TestUser
{
    private function __construct()
    {
    }

    public static function factory(): UserFactory
    {
        return new UserFactory();
    }

    /**
     * @param list<string> $roles
     * @param list<string> $permissions
     * @param array<string, mixed> $attributes
     */
    public static function create(
        string $id = 'user-1',
        ?string $password = 'password',
        array $roles = ['user'],
        array $permissions = [],
        array $attributes = [],
    ): GenericUser {
        return self::factory()->create($id, $password, $roles, $permissions, $attributes);
    }

    /**
     * @param list<string> $roles
     * @param list<string> $permissions
     * @param array<string, mixed> $attributes
     */
    public static function withPassword(
        string $id,
        string $password,
        array $roles = ['user'],
        array $permissions = [],
        array $attributes = [],
    ): GenericUser {
        return self::factory()->create($id, $password, $roles, $permissions, $attributes);
    }

    /**
     * @param list<string> $roles
     * @param list<string> $permissions
     * @param array<string, mixed> $attributes
     */
    public static function withoutPassword(
        string $id = 'user-1',
        array $roles = ['user'],
        array $permissions = [],
        array $attributes = [],
    ): GenericUser {
        return self::factory()->create($id, null, $roles, $permissions, $attributes);
    }

    /**
     * @param list<string> $roles
     * @param list<string> $permissions
     * @param array<string, mixed> $attributes
     */
    public static function withHash(
        string $id,
        string $passwordHash,
        array $roles = ['user'],
        array $permissions = [],
        array $attributes = [],
    ): GenericUser {
        return new GenericUser($id, $passwordHash, $roles, $permissions, $attributes);
    }
}
