<?php

declare(strict_types=1);

namespace Renesans\Auth;

use InvalidArgumentException;
use Renesans\Auth\Contracts\UserInterface;

final readonly class GenericUser implements UserInterface
{
    /**
     * @param list<string> $roles
     * @param list<string> $permissions
     * @param array<string, mixed> $attributes
     */
    public function __construct(
        private string $id,
        private ?string $passwordHash = null,
        private array $roles = [],
        private array $permissions = [],
        private array $attributes = [],
    ) {
        if (trim($this->id) === '' || str_contains($this->id, "\0")) {
            throw new InvalidArgumentException('User identifier must be a non-empty string without null bytes.');
        }

        self::assertStringList($this->roles, 'roles');
        self::assertStringList($this->permissions, 'permissions');

        self::assertAttributeKeys($this->attributes);
    }

    public function getAuthIdentifier(): string
    {
        return $this->id;
    }

    public function getAuthPassword(): ?string
    {
        return $this->passwordHash;
    }

    public function getRoles(): array
    {
        return $this->roles;
    }

    public function getPermissions(): array
    {
        return $this->permissions;
    }

    public function withPassword(string $passwordHash): static
    {
        return new self(
            $this->id,
            $passwordHash,
            $this->roles,
            $this->permissions,
            $this->attributes,
        );
    }

    /**
     * @param list<string> $roles
     */
    public function withRoles(array $roles): static
    {
        return new self(
            $this->id,
            $this->passwordHash,
            $roles,
            $this->permissions,
            $this->attributes,
        );
    }

    /**
     * @param list<string> $permissions
     */
    public function withPermissions(array $permissions): static
    {
        return new self(
            $this->id,
            $this->passwordHash,
            $this->roles,
            $permissions,
            $this->attributes,
        );
    }

    /**
     * @param array<string, mixed> $attributes
     */
    public function withAttributes(array $attributes): static
    {
        return new self(
            $this->id,
            $this->passwordHash,
            $this->roles,
            $this->permissions,
            $attributes,
        );
    }

    public function getAttribute(string $key, mixed $default = null): mixed
    {
        return array_key_exists($key, $this->attributes) ? $this->attributes[$key] : $default;
    }

    public function hasAttribute(string $key): bool
    {
        return array_key_exists($key, $this->attributes);
    }

    /**
     * @return array<string, mixed>
     */
    public function getAttributes(): array
    {
        return $this->attributes;
    }

    public function getName(): ?string
    {
        $value = $this->attributes['name'] ?? null;

        return is_string($value) ? $value : null;
    }

    public function getEmail(): ?string
    {
        $value = $this->attributes['email'] ?? null;

        return is_string($value) ? $value : null;
    }

    /**
     * @param array<array-key, mixed> $attributes
     */
    private static function assertAttributeKeys(array $attributes): void
    {
        foreach ($attributes as $key => $value) {
            if (!is_string($key) || $key === '') {
                throw new InvalidArgumentException('User attribute keys must be non-empty strings.');
            }
        }
    }

    /**
     * @param array<array-key, mixed> $values
     */
    private static function assertStringList(array $values, string $name): void
    {
        if (!array_is_list($values)) {
            throw new InvalidArgumentException(sprintf('User %s must be a list of strings.', $name));
        }

        foreach ($values as $value) {
            if (!is_string($value) || $value === '') {
                throw new InvalidArgumentException(sprintf('User %s must contain only non-empty strings.', $name));
            }
        }
    }
}
