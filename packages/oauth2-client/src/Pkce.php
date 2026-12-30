<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Client;

use InvalidArgumentException;
use Renesans\Jwt\Base64Url;
use Renesans\Jwt\Exception\InvalidTokenException;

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
        return Base64Url::encode($data);
    }

    public static function base64UrlDecode(string $data): string
    {
        try {
            return Base64Url::decode($data);
        } catch (InvalidTokenException $exception) {
            throw new InvalidArgumentException('Invalid base64url input', 0, $exception);
        }
    }
}
