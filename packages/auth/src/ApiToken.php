<?php

declare(strict_types=1);

namespace Renesans\Auth;

use InvalidArgumentException;

final readonly class ApiToken
{
    /**
     * @param list<string> $permissions
     * @param array<string, mixed> $metadata
     */
    public function __construct(
        public string $id,
        public string $name,
        public string $userId,
        public array $permissions = [],
        public ?int $expiresAt = null,
        public ?int $lastUsedAt = null,
        public ?int $revokedAt = null,
        public int $createdAt = 0,
        public array $metadata = [],
        public string $tokenHash = '',
        public string $fingerprint = '',
    ) {
        if ($id === '' || str_contains($id, "\0")) {
            throw new InvalidArgumentException('API token id must be a non-empty string without null bytes.');
        }

        if ($name === '' || str_contains($name, "\0")) {
            throw new InvalidArgumentException('API token name must be a non-empty string without null bytes.');
        }

        if ($userId === '' || str_contains($userId, "\0")) {
            throw new InvalidArgumentException('API token user id must be a non-empty string without null bytes.');
        }

        self::assertStringList($this->permissions, 'permissions');
        self::assertMetadataKeys($metadata);

        if ($expiresAt !== null && $expiresAt < 0) {
            throw new InvalidArgumentException('API token expiration timestamp must not be negative.');
        }

        if ($lastUsedAt !== null && $lastUsedAt < 0) {
            throw new InvalidArgumentException('API token last used timestamp must not be negative.');
        }

        if ($revokedAt !== null && $revokedAt < 0) {
            throw new InvalidArgumentException('API token revoked timestamp must not be negative.');
        }

        if ($createdAt < 0) {
            throw new InvalidArgumentException('API token created timestamp must not be negative.');
        }
    }

    public function isRevoked(): bool
    {
        return $this->revokedAt !== null;
    }

    public function isExpired(int $now): bool
    {
        return $this->expiresAt !== null && $this->expiresAt <= $now;
    }

    public function isActive(int $now): bool
    {
        return !$this->isRevoked() && !$this->isExpired($now);
    }

    public function hasPermission(string $permission): bool
    {
        if ($permission === '') {
            return false;
        }

        foreach ($this->permissions as $tokenPermission) {
            if ($tokenPermission === $permission || $tokenPermission === '*') {
                return true;
            }
        }

        return false;
    }

    public function restrictsPermissions(): bool
    {
        return $this->permissions !== [] && !in_array('*', $this->permissions, true);
    }

    public function withLastUsedAt(int $lastUsedAt): self
    {
        return new self(
            $this->id,
            $this->name,
            $this->userId,
            $this->permissions,
            $this->expiresAt,
            $lastUsedAt,
            $this->revokedAt,
            $this->createdAt,
            $this->metadata,
            $this->tokenHash,
            $this->fingerprint,
        );
    }

    public function withRevokedAt(int $revokedAt): self
    {
        return new self(
            $this->id,
            $this->name,
            $this->userId,
            $this->permissions,
            $this->expiresAt,
            $this->lastUsedAt,
            $revokedAt,
            $this->createdAt,
            $this->metadata,
            $this->tokenHash,
            $this->fingerprint,
        );
    }

    /**
     * @param list<string> $permissions
     * @param array<string, mixed> $metadata
     */
    public function withDetails(?string $name = null, ?array $permissions = null, ?int $expiresAt = null, ?array $metadata = null): self
    {
        return new self(
            $this->id,
            $name ?? $this->name,
            $this->userId,
            $permissions ?? $this->permissions,
            $expiresAt ?? $this->expiresAt,
            $this->lastUsedAt,
            $this->revokedAt,
            $this->createdAt,
            $metadata ?? $this->metadata,
            $this->tokenHash,
            $this->fingerprint,
        );
    }

    /**
     * @param array<array-key, mixed> $metadata
     */
    private static function assertMetadataKeys(array $metadata): void
    {
        foreach ($metadata as $key => $value) {
            if (!is_string($key) || $key === '') {
                throw new InvalidArgumentException('API token metadata keys must be non-empty strings.');
            }
        }
    }

    /**
     * @param array<array-key, mixed> $values
     */
    private static function assertStringList(array $values, string $name): void
    {
        if (!array_is_list($values)) {
            throw new InvalidArgumentException(sprintf('API token %s must be a list of strings.', $name));
        }

        foreach ($values as $value) {
            if (!is_string($value) || $value === '') {
                throw new InvalidArgumentException(sprintf('API token %s must contain only non-empty strings.', $name));
            }
        }
    }
}
