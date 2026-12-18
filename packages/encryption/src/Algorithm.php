<?php

declare(strict_types=1);

namespace Renesans\Encryption;

enum Algorithm: string
{
    case XChaCha20Poly1305 = 'xchacha20poly1305';

    public function nonceLength(): int
    {
        return match ($this) {
            self::XChaCha20Poly1305 => \SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES,
        };
    }

    public function tagLength(): int
    {
        return match ($this) {
            self::XChaCha20Poly1305 => \SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES,
        };
    }

    public function keyLength(): int
    {
        return match ($this) {
            self::XChaCha20Poly1305 => \SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES,
        };
    }
}
