<?php

declare(strict_types=1);

namespace Renesans\Auth;

interface PasswordResetStoreInterface
{
    public function save(PasswordResetToken $token): void;

    public function findByTokenHash(string $tokenHash): ?PasswordResetToken;

    public function consume(string $tokenHash, int $now): ?PasswordResetToken;

    public function deleteByTokenHash(string $tokenHash): bool;

    public function deleteForUser(string $userId): void;

    public function gc(int $now): int;
}
