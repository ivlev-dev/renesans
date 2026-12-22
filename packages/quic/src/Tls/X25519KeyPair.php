<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls;

use InvalidArgumentException;
use Renesans\Quic\QuicException;
use SodiumException;

final readonly class X25519KeyPair
{
    public function __construct(
        public string $privateKeyBytes,
        public string $publicKey,
    ) {
        if (\strlen($this->privateKeyBytes) !== 32 || \strlen($this->publicKey) !== 32) {
            throw new InvalidArgumentException('X25519 keys must be 32 bytes');
        }
    }

    public function sharedSecret(string $peerPublicKey): string
    {
        if (\strlen($peerPublicKey) !== 32) {
            throw new InvalidArgumentException('X25519 peer public key must be 32 bytes');
        }

        try {
            $shared = \sodium_crypto_scalarmult($this->privateKeyBytes, $peerPublicKey);
        } catch (SodiumException $exception) {
            throw new QuicException('X25519 key agreement failed', 0, $exception);
        }

        if (\strlen($shared) !== 32 || $shared === \str_repeat("\0", 32)) {
            throw new QuicException('X25519 key agreement failed');
        }

        return $shared;
    }
}
