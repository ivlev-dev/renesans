<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Security;

use InvalidArgumentException;
use Renesans\Jwt\Base64Url;

final class TokenGenerator
{
    public static function generate(int $bytes = 32): string
    {
        if ($bytes < 16) {
            throw new InvalidArgumentException('Token entropy must be at least 16 bytes');
        }

        return Base64Url::encode(random_bytes($bytes));
    }

    public static function generateCode(): string
    {
        return self::generate(32);
    }

    public static function generateJti(): string
    {
        return self::generate(16);
    }

    public static function hash(string $value): string
    {
        return hash('sha256', $value);
    }
}
