<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls;

use InvalidArgumentException;
use Renesans\Quic\QuicException;

final class X25519
{
    private const string PKCS8_PREFIX_HEX = '302e020100300506032b656e04220420';

    public static function generate(): X25519KeyPair
    {
        $private = @\openssl_pkey_new(['private_key_type' => \OPENSSL_KEYTYPE_X25519]);

        if ($private === false) {
            throw new QuicException('Failed to generate X25519 key pair');
        }

        $details = \openssl_pkey_get_details($private);

        if ($details === false || !isset($details['x25519']) || !\is_array($details['x25519'])) {
            throw new QuicException('Failed to extract X25519 key pair');
        }

        /** @var array{priv_key: string, pub_key: string} $x25519 */
        $x25519 = $details['x25519'];

        return new X25519KeyPair($private, $x25519['priv_key'], $x25519['pub_key']);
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

        $pem = X25519KeyPair::derToPem('PRIVATE KEY', $prefix . $privateKeyBytes);
        $private = @\openssl_pkey_get_private($pem);

        if ($private === false) {
            throw new QuicException('Failed to import X25519 private key');
        }

        $details = \openssl_pkey_get_details($private);

        if ($details === false || !isset($details['x25519']) || !\is_array($details['x25519'])) {
            throw new QuicException('Failed to extract X25519 public key');
        }

        /** @var array{priv_key: string, pub_key: string} $x25519 */
        $x25519 = $details['x25519'];

        return new X25519KeyPair($private, $privateKeyBytes, $x25519['pub_key']);
    }
}
