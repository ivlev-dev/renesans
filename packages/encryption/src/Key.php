<?php

declare(strict_types=1);

namespace Renesans\Encryption;

final readonly class Key
{
    public function __construct(private string $bytes)
    {
        if (strlen($bytes) !== Algorithm::XChaCha20Poly1305->keyLength()) {
            throw new InvalidKeyException('Encryption key must be exactly 32 bytes');
        }
    }

    public static function fromBytes(string $bytes): self
    {
        return new self($bytes);
    }

    public static function fromBase64(string $encoded): self
    {
        $trimmed = trim($encoded);
        $normalized = rtrim(strtr($trimmed, '-_', '+/'), '=');
        $decoded = base64_decode($normalized, true);
        if ($decoded === false || strlen($decoded) !== 32) {
            throw new InvalidKeyException('Encryption key must be base64 encoded 32 bytes');
        }

        return new self($decoded);
    }

    public static function fromHex(string $hex): self
    {
        $hex = trim($hex);
        if (strlen($hex) !== 64 || !ctype_xdigit($hex)) {
            throw new InvalidKeyException('Encryption key must be 64 hex characters');
        }

        $decoded = hex2bin($hex);
        if ($decoded === false) {
            throw new InvalidKeyException('Invalid hex encryption key');
        }

        return new self($decoded);
    }

    public static function derive(
        string $secret,
        string $salt = '',
        KeyDerivation $derivation = KeyDerivation::V2,
    ): self {
        if ($secret === '') {
            throw new InvalidKeyException('Secret must not be empty');
        }

        $key = match ($derivation) {
            KeyDerivation::V2 => hash_hkdf('sha256', $secret, 32, 'renesans-encryption-v1', $salt),
            KeyDerivation::V1Legacy => hash_hkdf('sha256', $secret, 32, 'renesans-encryption-v1' . $salt),
        };

        return new self($key);
    }

    public static function deriveLegacy(string $secret, string $salt = ''): self
    {
        return self::derive($secret, $salt, KeyDerivation::V1Legacy);
    }

    public function bytes(): string
    {
        return $this->bytes;
    }
}
