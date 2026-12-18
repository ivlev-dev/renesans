<?php

declare(strict_types=1);

namespace Renesans\TwoFactor\Internal;

use InvalidArgumentException;

final class OtpCode
{
    private const string WHITESPACE = " \t\n\r\v\f";

    private const array WHITESPACE_MAP = [
        ' ' => '',
        "\t" => '',
        "\n" => '',
        "\r" => '',
        "\v" => '',
        "\f" => '',
    ];

    public static function generate(string $secretBytes, int $counter, string $algorithm, int $digits): string
    {
        if ($secretBytes === '') {
            throw new InvalidArgumentException('OTP secret must not be empty.');
        }

        if ($counter < 0) {
            throw new InvalidArgumentException('OTP counter must not be negative.');
        }

        if ($digits < 6 || $digits > 8) {
            throw new InvalidArgumentException('OTP digits must be between 6 and 8.');
        }

        return self::generateValidated($secretBytes, $counter, $algorithm, $digits);
    }

    public static function generateValidated(string $secretBytes, int $counter, string $algorithm, int $digits): string
    {
        $hash = hash_hmac($algorithm, pack('J', $counter), $secretBytes, true);
        $offset = ord($hash[-1]) & 0x0F;
        $binary = ((ord($hash[$offset]) & 0x7F) << 24)
            | (ord($hash[$offset + 1]) << 16)
            | (ord($hash[$offset + 2]) << 8)
            | ord($hash[$offset + 3]);
        $modulo = match ($digits) {
            6 => 1_000_000,
            7 => 10_000_000,
            default => 100_000_000,
        };
        $value = $binary % $modulo;

        return str_pad((string) $value, $digits, '0', STR_PAD_LEFT);
    }

    public static function normalize(string $code, int $digits): ?string
    {
        $length = strlen($code);

        if ($length === $digits) {
            return ctype_digit($code) ? $code : null;
        }

        if ($length < $digits || strpbrk($code, self::WHITESPACE) === false) {
            return null;
        }

        $normalized = strtr($code, self::WHITESPACE_MAP);

        if (strlen($normalized) !== $digits || !ctype_digit($normalized)) {
            return null;
        }

        return $normalized;
    }
}
