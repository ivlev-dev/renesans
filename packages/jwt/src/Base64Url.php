<?php

declare(strict_types=1);

namespace Renesans\Jwt;

use Renesans\Jwt\Exception\InvalidTokenException;

final class Base64Url
{
    private const string ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_';

    public static function encode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    public static function decode(string $data): string
    {
        $length = strlen($data);

        if ($length === 0) {
            throw new InvalidTokenException('Empty base64url segment');
        }

        if (strspn($data, self::ALPHABET) !== $length) {
            throw new InvalidTokenException('Invalid base64url characters');
        }

        $remainder = $length & 3;

        if ($remainder === 1) {
            throw new InvalidTokenException('Invalid base64url length');
        }

        $normalized = strpbrk($data, '-_') === false ? $data : strtr($data, '-_', '+/');

        if ($remainder !== 0) {
            $normalized .= $remainder === 2 ? '==' : '=';
        }

        $decoded = base64_decode($normalized, true);

        if ($decoded === false) {
            throw new InvalidTokenException('Invalid base64url encoding');
        }

        return $decoded;
    }
}
