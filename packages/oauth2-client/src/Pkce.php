<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Client;

use InvalidArgumentException;

final class Pkce
{
    public static function generateVerifier(int $bytes = 32): string
    {
        if ($bytes < 32) {
            throw new InvalidArgumentException('PKCE verifier requires at least 32 random bytes');
        }

        return self::base64UrlEncode(random_bytes($bytes));
    }

    public static function challengeS256(string $verifier): string
    {
        if ($verifier === '') {
            throw new InvalidArgumentException('PKCE verifier must not be empty');
        }

        return self::base64UrlEncode(hash('sha256', $verifier, true));
    }

    public static function challengePlain(string $verifier): string
    {
        if ($verifier === '') {
            throw new InvalidArgumentException('PKCE verifier must not be empty');
        }

        return $verifier;
    }

    public static function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    public static function base64UrlDecode(string $data): string
    {
        $remainder = strlen($data) % 4;
        if ($remainder === 1) {
            throw new InvalidArgumentException('Invalid base64url input');
        }

        $padded = $remainder === 0 ? $data : $data . str_repeat('=', 4 - $remainder);
        $decoded = base64_decode(strtr($padded, '-_', '+/'), true);

        if ($decoded === false) {
            throw new InvalidArgumentException('Invalid base64url input');
        }

        return $decoded;
    }
}
