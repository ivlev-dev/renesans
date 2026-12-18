<?php

declare(strict_types=1);

namespace Renesans\Auth;

use InvalidArgumentException;

final readonly class EmailVerificationOptions
{
    public function __construct(
        public int $ttl = 86400,
        public int $tokenBytes = 32,
    ) {
        if ($ttl < 1) {
            throw new InvalidArgumentException('Email verification token TTL must be positive.');
        }

        if ($tokenBytes < 16 || $tokenBytes > 64) {
            throw new InvalidArgumentException('Email verification token size must be between 16 and 64 bytes.');
        }
    }
}
