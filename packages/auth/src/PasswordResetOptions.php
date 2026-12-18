<?php

declare(strict_types=1);

namespace Renesans\Auth;

use InvalidArgumentException;

final readonly class PasswordResetOptions
{
    public function __construct(
        public int $ttl = 3600,
        public int $tokenBytes = 32,
    ) {
        if ($ttl < 1) {
            throw new InvalidArgumentException('Password reset token TTL must be positive.');
        }

        if ($tokenBytes < 16 || $tokenBytes > 64) {
            throw new InvalidArgumentException('Password reset token size must be between 16 and 64 bytes.');
        }
    }
}
