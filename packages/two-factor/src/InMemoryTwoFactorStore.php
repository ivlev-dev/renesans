<?php

declare(strict_types=1);

namespace Renesans\TwoFactor;

use InvalidArgumentException;
use Renesans\TwoFactor\Internal\VerificationStoreInterface;

final class InMemoryTwoFactorStore implements TwoFactorStoreInterface, VerificationStoreInterface
{
    /**
     * @var array<string, string>
     */
    private array $secrets = [];

    /**
     * @var array<string, string>
     */
    private array $pendingSecrets = [];

    /**
     * @var array<string, list<string>>
     */
    private array $pendingRecoveryCodes = [];

    /**
     * @var array<string, bool>
     */
    private array $enabled = [];

    public function storeSecret(string $userId, string $secretBytes): void
    {
        self::assertUserId($userId);
        self::assertSecret($secretBytes);
        $this->secrets[$userId] = $secretBytes;
    }

    public function getSecret(string $userId): ?string
    {
        self::assertUserId($userId);

        return $this->secrets[$userId] ?? null;
    }

    public function getEnabledSecret(string $userId): ?string
    {
        self::assertUserId($userId);

        if (!isset($this->enabled[$userId])) {
            return null;
        }

        return $this->secrets[$userId] ?? null;
    }

    public function storePendingSecret(string $userId, string $secretBytes): void
    {
        self::assertUserId($userId);
        self::assertSecret($secretBytes);
        $this->pendingSecrets[$userId] = $secretBytes;
    }

    public function getPendingSecret(string $userId): ?string
    {
        self::assertUserId($userId);

        return $this->pendingSecrets[$userId] ?? null;
    }

    public function clearPendingSecret(string $userId): void
    {
        self::assertUserId($userId);
        unset($this->pendingSecrets[$userId]);
    }

    public function storePendingRecoveryCodes(string $userId, array $hashedCodes): void
    {
        self::assertUserId($userId);
        $normalized = self::normalizeHashes($hashedCodes);

        if ($normalized === []) {
            unset($this->pendingRecoveryCodes[$userId]);

            return;
        }

        $this->pendingRecoveryCodes[$userId] = $normalized;
    }

    public function getPendingRecoveryCodes(string $userId): array
    {
        self::assertUserId($userId);

        return $this->pendingRecoveryCodes[$userId] ?? [];
    }

    public function clearPendingRecoveryCodes(string $userId): void
    {
        self::assertUserId($userId);
        unset($this->pendingRecoveryCodes[$userId]);
    }

    public function enable(string $userId): void
    {
        self::assertUserId($userId);

        if (!isset($this->secrets[$userId])) {
            throw new TwoFactorException('Cannot enable two-factor authentication without a stored secret.');
        }

        $this->enabled[$userId] = true;
    }

    public function disable(string $userId): void
    {
        self::assertUserId($userId);
        unset($this->enabled[$userId]);
    }

    public function isEnabled(string $userId): bool
    {
        self::assertUserId($userId);

        return $this->enabled[$userId] ?? false;
    }

    public function delete(string $userId): void
    {
        self::assertUserId($userId);
        unset(
            $this->secrets[$userId],
            $this->pendingSecrets[$userId],
            $this->pendingRecoveryCodes[$userId],
            $this->enabled[$userId],
        );
    }

    /**
     * @param array<array-key, mixed> $hashedCodes
     * @return list<string>
     */
    private static function normalizeHashes(array $hashedCodes): array
    {
        if (!array_is_list($hashedCodes)) {
            throw new InvalidArgumentException('Hashed recovery codes must be a list.');
        }

        $normalized = [];

        foreach ($hashedCodes as $hash) {
            if (!is_string($hash) || $hash === '') {
                throw new InvalidArgumentException('Hashed recovery codes must be non-empty strings.');
            }

            $normalized[] = $hash;
        }

        return $normalized;
    }

    private static function assertUserId(string $userId): void
    {
        if ($userId === '' || str_contains($userId, "\0")) {
            throw new InvalidArgumentException('User ID must be a non-empty string without null bytes.');
        }
    }

    private static function assertSecret(string $secretBytes): void
    {
        if ($secretBytes === '') {
            throw new InvalidArgumentException('Two-factor secret must not be empty.');
        }
    }
}
