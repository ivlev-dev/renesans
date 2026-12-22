<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls;

use InvalidArgumentException;
use Random\RandomException;
use Renesans\Quic\QuicException;
use Renesans\Quic\Tls\Internal\X25519OpenSsl;
use SodiumException;

final class X25519
{
    public static function generate(): X25519KeyPair
    {
        if (!\extension_loaded('sodium')) {
            return X25519OpenSsl::generate();
        }

        try {
            return self::fromPrivateKey(\random_bytes(32));
        } catch (RandomException $exception) {
            throw new QuicException('Failed to generate X25519 key pair', 0, $exception);
        }
    }

    public static function fromPrivateKey(string $privateKeyBytes): X25519KeyPair
    {
        if (\strlen($privateKeyBytes) !== 32) {
            throw new InvalidArgumentException('X25519 private key must be 32 bytes');
        }

        if (!\extension_loaded('sodium')) {
            return X25519OpenSsl::fromPrivateKey($privateKeyBytes);
        }

        try {
            $publicKey = \sodium_crypto_scalarmult_base($privateKeyBytes);
        } catch (SodiumException $exception) {
            throw new QuicException('Failed to derive X25519 public key', 0, $exception);
        }

        return new X25519KeyPair($privateKeyBytes, $publicKey);
    }
}
