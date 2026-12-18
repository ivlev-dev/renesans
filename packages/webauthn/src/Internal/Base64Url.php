<?php

declare(strict_types=1);

namespace Renesans\WebAuthn\Internal;

use InvalidArgumentException;

final class Base64Url
{
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_';

    public static function encode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    public static function decode(string $value): string
    {
        $length = strlen($value);

        if (strspn($value, self::ALPHABET) !== $length) {
            throw new InvalidArgumentException('Value is not valid base64url.');
        }

        $remainder = $length & 3;

        if ($remainder === 1) {
            throw new InvalidArgumentException('Value has an invalid base64url length.');
        }

        $padded = $remainder === 0 ? $value : $value . str_repeat('=', 4 - $remainder);
        $decoded = base64_decode(strtr($padded, '-_', '+/'), true);

        if ($decoded === false) {
            throw new InvalidArgumentException('Value is not valid base64url.');
        }

        return $decoded;
    }
}
