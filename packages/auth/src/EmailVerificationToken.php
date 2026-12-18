<?php

declare(strict_types=1);

namespace Renesans\Auth;

use InvalidArgumentException;

final readonly class EmailVerificationToken
{
    public function __construct(
        public string $userId,
        public string $tokenHash,
        public int $expiresAt,
        public int $createdAt = 0,
    ) {
        if ($userId === '' || str_contains($userId, "\0")) {
            throw new InvalidArgumentException('Email verification user id must be a non-empty string without null bytes.');
        }

        if ($tokenHash === '' || str_contains($tokenHash, "\0")) {
            throw new InvalidArgumentException('Email verification token hash must be a non-empty string without null bytes.');
        }

        if ($expiresAt < 0 || $createdAt < 0) {
            throw new InvalidArgumentException('Email verification token timestamps must not be negative.');
        }
    }

    public function isExpired(int $now): bool
    {
        return $this->expiresAt <= $now;
    }
}
