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
        public ?string $email = null,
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

        if ($email !== null && ($email === '' || preg_match('/[\x00-\x1F\x7F]/', $email) === 1)) {
            throw new InvalidArgumentException('Email verification email must be a non-empty string without control characters.');
        }
    }

    public function isExpired(int $now): bool
    {
        return $this->expiresAt <= $now;
    }
}
