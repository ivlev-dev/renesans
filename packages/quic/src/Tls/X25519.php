<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls;

use InvalidArgumentException;
use Renesans\Quic\QuicException;
use SodiumException;

final class X25519
{
    public static function generate(): X25519KeyPair
    {
        try {
            return self::fromPrivateKey(\random_bytes(32));
        } catch (\Random\RandomException $exception) {
            throw new QuicException('Failed to generate X25519 key pair', 0, $exception);
        }
    }

    public static function fromPrivateKey(string $privateKeyBytes): X25519KeyPair
    {
        if (\strlen($privateKeyBytes) !== 32) {
            throw new InvalidArgumentException('X25519 private key must be 32 bytes');
        }

        try {
            $publicKey = \sodium_crypto_scalarmult_base($privateKeyBytes);
        } catch (SodiumException $exception) {
            throw new QuicException('Failed to derive X25519 public key', 0, $exception);
        }

        return new X25519KeyPair($privateKeyBytes, $publicKey);
    }
}
