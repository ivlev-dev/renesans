<?php

declare(strict_types=1);

namespace Renesans\Auth;

interface EmailVerificationStoreInterface
{
    public function save(EmailVerificationToken $token): void;

    public function findByTokenHash(string $tokenHash): ?EmailVerificationToken;

    public function consume(string $tokenHash, int $now): ?EmailVerificationToken;

    public function deleteByTokenHash(string $tokenHash): bool;

    public function deleteForUser(string $userId): void;

    public function gc(int $now): int;
}
