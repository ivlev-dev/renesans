<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Security;

use InvalidArgumentException;
use Renesans\Jwt\Base64Url;

final class Pkce
{
    public const METHOD_S256 = 'S256';

    public const METHOD_PLAIN = 'plain';

    private const VERIFIER_CHARS = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-._~';

    private const S256_CHARS = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_-';

    public static function isValidVerifier(string $verifier): bool
    {
        $length = strlen($verifier);

        return $length >= 43 && $length <= 128 && strspn($verifier, self::VERIFIER_CHARS) === $length;
    }

    public static function isValidMethod(string $method): bool
    {
        return $method === self::METHOD_S256 || $method === self::METHOD_PLAIN;
    }

    public static function isValidChallenge(string $challenge, string $method): bool
    {
        if ($method === self::METHOD_S256) {
            return strlen($challenge) === 43 && strspn($challenge, self::S256_CHARS) === 43;
        }

        if ($method === self::METHOD_PLAIN) {
            return self::isValidVerifier($challenge);
        }

        return false;
    }

    public static function challengeFromVerifier(string $verifier, string $method = self::METHOD_S256): string
    {
        if (!self::isValidVerifier($verifier)) {
            throw new InvalidArgumentException('Invalid PKCE code verifier');
        }

        if ($method === self::METHOD_S256) {
            return Base64Url::encode(hash('sha256', $verifier, true));
        }

        if ($method === self::METHOD_PLAIN) {
            return $verifier;
        }

        throw new InvalidArgumentException(sprintf('Unsupported PKCE method: %s', $method));
    }

    public static function verify(string $verifier, string $challenge, string $method = self::METHOD_S256): bool
    {
        if (!self::isValidVerifier($verifier)) {
            return false;
        }

        if ($method === self::METHOD_S256) {
            if (strlen($challenge) !== 43 || strspn($challenge, self::S256_CHARS) !== 43) {
                return false;
            }

            $computed = Base64Url::encode(hash('sha256', $verifier, true));

            return hash_equals($challenge, $computed);
        }

        if ($method === self::METHOD_PLAIN) {
            return hash_equals($challenge, $verifier);
        }

        return false;
    }
}
