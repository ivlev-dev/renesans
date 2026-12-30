<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Client;

use InvalidArgumentException;
use Renesans\Encryption\Encrypter;
use Throwable;

final class SensitivePayloadCipher
{
    private const string PREFIX = 'enc:';

    public static function encode(string $payload, ?string $key): string
    {
        if ($key === null) {
            return $payload;
        }

        return self::PREFIX . Encrypter::fromSecret($key)->encrypt($payload);
    }

    public static function decode(string $payload, ?string $key): ?string
    {
        if ($key === null) {
            return str_starts_with($payload, self::PREFIX) ? null : $payload;
        }

        if (!str_starts_with($payload, self::PREFIX)) {
            return null;
        }

        try {
            return Encrypter::fromSecret($key)->decrypt(substr($payload, strlen(self::PREFIX)));
        } catch (Throwable) {
            return null;
        }
    }

    public static function validateConfiguration(?string $key, bool $allowPlaintext, string $context): void
    {
        if ($key !== null) {
            if ($key === '') {
                throw new InvalidArgumentException('Encryption key must not be empty');
            }

            return;
        }

        if (!$allowPlaintext) {
            throw new InvalidArgumentException(sprintf(
                '%s requires an encryptionKey; pass allowPlaintext: true to explicitly opt in to storing plaintext in Redis',
                $context,
            ));
        }
    }
}
