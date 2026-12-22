<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls;

use InvalidArgumentException;
use OpenSSLAsymmetricKey;
use Renesans\Quic\QuicException;

final readonly class X25519KeyPair
{
    private const string SPKI_PREFIX = '302a300506032b656e032100';

    public function __construct(
        private OpenSSLAsymmetricKey $privateKey,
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

        $prefix = \hex2bin(self::SPKI_PREFIX);

        if ($prefix === false) {
            throw new \LogicException('Invalid X25519 SPKI prefix');
        }

        $pem = self::derToPem('PUBLIC KEY', $prefix . $peerPublicKey);
        $public = @\openssl_pkey_get_public($pem);

        if ($public === false) {
            throw new QuicException('Failed to import X25519 peer public key');
        }

        $shared = @\openssl_pkey_derive($public, $this->privateKey, 32);

        if ($shared === false || \strlen($shared) !== 32) {
            throw new QuicException('X25519 key agreement failed');
        }

        if ($shared === \str_repeat("\0", 32)) {
            throw new QuicException('X25519 produced an all-zero shared secret');
        }

        return $shared;
    }

    /**
     * @internal
     */
    public static function derToPem(string $label, string $der): string
    {
        $encoded = \chunk_split(\base64_encode($der), 64, "\n");

        return '-----BEGIN ' . $label . "-----\n" . $encoded . '-----END ' . $label . "-----\n";
    }
}
