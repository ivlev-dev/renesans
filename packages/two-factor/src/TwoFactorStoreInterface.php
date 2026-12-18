<?php

declare(strict_types=1);

namespace Renesans\TwoFactor;

interface TwoFactorStoreInterface
{
    public function storeSecret(string $userId, string $secretBytes): void;

    public function getSecret(string $userId): ?string;

    public function storePendingSecret(string $userId, string $secretBytes): void;

    public function getPendingSecret(string $userId): ?string;

    public function clearPendingSecret(string $userId): void;

    /**
     * @param list<string> $hashedCodes
     */
    public function storePendingRecoveryCodes(string $userId, array $hashedCodes): void;

    /**
     * @return list<string>
     */
    public function getPendingRecoveryCodes(string $userId): array;

    public function clearPendingRecoveryCodes(string $userId): void;

    public function enable(string $userId): void;

    public function disable(string $userId): void;

    public function isEnabled(string $userId): bool;

    public function delete(string $userId): void;
}
