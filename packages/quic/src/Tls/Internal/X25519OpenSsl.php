<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls\Internal;

use InvalidArgumentException;
use OpenSSLAsymmetricKey;
use Renesans\Quic\QuicException;
use Renesans\Quic\Tls\X25519KeyPair;

/**
 * OpenSSL fallback for X25519 when ext-sodium is unavailable.
 *
 * @internal
 */
final class X25519OpenSsl
{
    private const string PKCS8_PREFIX_HEX = '302e020100300506032b656e04220420';
    private const string SPKI_PREFIX_HEX = '302a300506032b656e032100';

    public static function generate(): X25519KeyPair
    {
        // Invalid key/certificate material is expected input; failure is reported via false.
        $privateKey = @\openssl_pkey_new(['private_key_type' => \OPENSSL_KEYTYPE_X25519]);

        if ($privateKey === false) {
            throw new QuicException('Failed to generate X25519 key pair via OpenSSL');
        }

        [$privateBytes, $publicKey] = self::extractKeyPair($privateKey);

        return new X25519KeyPair($privateBytes, $publicKey, $privateKey);
    }

    public static function fromPrivateKey(string $privateKeyBytes): X25519KeyPair
    {
        if (\strlen($privateKeyBytes) !== 32) {
            throw new InvalidArgumentException('X25519 private key must be 32 bytes');
        }

        $prefix = \hex2bin(self::PKCS8_PREFIX_HEX);

        if ($prefix === false) {
            throw new \LogicException('Invalid X25519 PKCS#8 prefix');
        }

        $pem = self::derToPem('PRIVATE KEY', $prefix . $privateKeyBytes);
        // Invalid key/certificate material is expected input; failure is reported via false.
        $privateKey = @\openssl_pkey_get_private($pem);

        if ($privateKey === false) {
            throw new QuicException('Failed to import X25519 private key via OpenSSL');
        }

        [, $publicKey] = self::extractKeyPair($privateKey);

        return new X25519KeyPair($privateKeyBytes, $publicKey, $privateKey);
    }

    public static function sharedSecret(OpenSSLAsymmetricKey $privateKey, string $peerPublicKey): string
    {
        if (\strlen($peerPublicKey) !== 32) {
            throw new InvalidArgumentException('X25519 peer public key must be 32 bytes');
        }

        $prefix = \hex2bin(self::SPKI_PREFIX_HEX);

        if ($prefix === false) {
            throw new \LogicException('Invalid X25519 SPKI prefix');
        }

        $pem = self::derToPem('PUBLIC KEY', $prefix . $peerPublicKey);
        // Invalid key/certificate material is expected input; failure is reported via false.
        $publicKey = @\openssl_pkey_get_public($pem);

        if ($publicKey === false) {
            throw new QuicException('Failed to import X25519 peer public key via OpenSSL');
        }

        // Invalid key/certificate material is expected input; failure is reported via false.
        $shared = @\openssl_pkey_derive($publicKey, $privateKey, 32);

        if ($shared === false || \strlen($shared) !== 32) {
            throw new QuicException('X25519 key agreement failed via OpenSSL');
        }

        return $shared;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private static function extractKeyPair(OpenSSLAsymmetricKey $key): array
    {
        $details = \openssl_pkey_get_details($key);

        if ($details === false || !isset($details['x25519']) || !\is_array($details['x25519'])) {
            throw new QuicException('Failed to extract X25519 key via OpenSSL');
        }

        /** @var array{priv_key?: mixed, pub_key?: mixed} $x25519 */
        $x25519 = $details['x25519'];
        $privateBytes = $x25519['priv_key'] ?? null;
        $publicKey = $x25519['pub_key'] ?? null;

        if (!\is_string($privateBytes) || !\is_string($publicKey) || \strlen($privateBytes) !== 32 || \strlen($publicKey) !== 32) {
            throw new QuicException('OpenSSL returned invalid X25519 key material');
        }

        return [$privateBytes, $publicKey];
    }

    private static function derToPem(string $label, string $der): string
    {
        return '-----BEGIN ' . $label . "-----\n"
            . \chunk_split(\base64_encode($der), 64, "\n")
            . '-----END ' . $label . "-----\n";
    }
}
