<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls;

use InvalidArgumentException;
use OpenSSLAsymmetricKey;
use Renesans\Quic\QuicException;
use Renesans\Quic\Tls\Internal\X25519OpenSsl;
use SodiumException;

final readonly class X25519KeyPair
{
    private const string ZERO_SECRET = "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00";

    public function __construct(
        public string $privateKeyBytes,
        public string $publicKey,
        private ?OpenSSLAsymmetricKey $openSslPrivateKey = null,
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

        if ($this->openSslPrivateKey !== null) {
            $shared = X25519OpenSsl::sharedSecret($this->openSslPrivateKey, $peerPublicKey);
        } else {
            if (!\extension_loaded('sodium')) {
                throw new QuicException('X25519 sodium key cannot be used without ext-sodium');
            }

            try {
                $shared = \sodium_crypto_scalarmult($this->privateKeyBytes, $peerPublicKey);
            } catch (SodiumException $exception) {
                throw new QuicException('X25519 key agreement failed', 0, $exception);
            }
        }

        if (\strlen($shared) !== 32 || $shared === self::ZERO_SECRET) {
            throw new QuicException('X25519 key agreement failed');
        }

        return $shared;
    }
}
