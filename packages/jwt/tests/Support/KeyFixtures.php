<?php

declare(strict_types=1);

namespace Renesans\Jwt\Tests\Support;

use OpenSSLAsymmetricKey;
use Renesans\Jwt\Base64Url;

final class KeyFixtures
{
    private static ?OpenSSLAsymmetricKey $rsaPrivate = null;

    /**
     * @var array<string, OpenSSLAsymmetricKey>
     */
    private static array $ecPrivate = [];

    private static ?string $edSecret = null;

    private static ?string $edPublic = null;

    public static function rsaPrivateKey(): OpenSSLAsymmetricKey
    {
        if (self::$rsaPrivate === null) {
            $key = openssl_pkey_new([
                'private_key_bits' => 2048,
                'private_key_type' => OPENSSL_KEYTYPE_RSA,
            ]);

            if ($key === false) {
                self::fail('Unable to generate RSA key');
            }

            self::$rsaPrivate = $key;
        }

        return self::$rsaPrivate;
    }

    public static function rsaPrivatePem(): string
    {
        $pem = '';

        if (!openssl_pkey_export(self::rsaPrivateKey(), $pem)) {
            self::fail('Unable to export RSA private key');
        }

        return $pem;
    }

    public static function rsaPublicPem(): string
    {
        $details = openssl_pkey_get_details(self::rsaPrivateKey());

        if ($details === false || !is_string($details['key'] ?? null)) {
            self::fail('Unable to export RSA public key');
        }

        return $details['key'];
    }

    public static function rsaOtherPrivateKey(): OpenSSLAsymmetricKey
    {
        $key = openssl_pkey_new([
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]);

        if ($key === false) {
            self::fail('Unable to generate RSA key');
        }

        return $key;
    }

    public static function ecPrivateKey(string $curve): OpenSSLAsymmetricKey
    {
        if (!isset(self::$ecPrivate[$curve])) {
            $key = openssl_pkey_new([
                'private_key_type' => OPENSSL_KEYTYPE_EC,
                'curve_name' => $curve,
            ]);

            if ($key === false) {
                self::fail('Unable to generate EC key');
            }

            self::$ecPrivate[$curve] = $key;
        }

        return self::$ecPrivate[$curve];
    }

    public static function ecPrivatePem(string $curve): string
    {
        $pem = '';

        if (!openssl_pkey_export(self::ecPrivateKey($curve), $pem)) {
            self::fail('Unable to export EC private key');
        }

        return $pem;
    }

    public static function ecPublicPem(string $curve): string
    {
        $details = openssl_pkey_get_details(self::ecPrivateKey($curve));

        if ($details === false || !is_string($details['key'] ?? null)) {
            self::fail('Unable to export EC public key');
        }

        return $details['key'];
    }

    public static function edSecretKey(): string
    {
        self::ensureEdKeys();

        return (string) self::$edSecret;
    }

    public static function edPublicKey(): string
    {
        self::ensureEdKeys();

        return (string) self::$edPublic;
    }

    /**
     * @return array<string, mixed>
     */
    public static function rsaJwkPublic(?string $kid = 'rsa-1'): array
    {
        return self::buildRsaJwk(false, $kid);
    }

    /**
     * @return array<string, mixed>
     */
    public static function rsaJwkPrivate(?string $kid = 'rsa-1'): array
    {
        return self::buildRsaJwk(true, $kid);
    }

    /**
     * @return array<string, mixed>
     */
    public static function ecJwk(string $curve, bool $private, ?string $kid = 'ec-1'): array
    {
        $key = self::ecPrivateKey($curve);
        $details = openssl_pkey_get_details($key);

        if ($details === false || !is_array($details['ec'] ?? null)) {
            self::fail('Unable to read EC details');
        }

        $ec = $details['ec'];
        $size = match ($curve) {
            'prime256v1' => 32,
            'secp384r1' => 48,
            'secp521r1' => 66,
            default => 0,
        };
        $jwk = [
            'kty' => 'EC',
            'crv' => match ($curve) {
                'prime256v1' => 'P-256',
                'secp384r1' => 'P-384',
                'secp521r1' => 'P-521',
                default => '',
            },
            'x' => Base64Url::encode(str_pad((string) $ec['x'], $size, "\x00", STR_PAD_LEFT)),
            'y' => Base64Url::encode(str_pad((string) $ec['y'], $size, "\x00", STR_PAD_LEFT)),
        ];

        if ($kid !== null) {
            $jwk['kid'] = $kid;
        }

        if ($private) {
            $jwk['d'] = Base64Url::encode(str_pad((string) $ec['d'], $size, "\x00", STR_PAD_LEFT));
        }

        return $jwk;
    }

    /**
     * @return array<string, mixed>
     */
    public static function edJwk(bool $private, ?string $kid = 'ed-1'): array
    {
        $jwk = [
            'kty' => 'OKP',
            'crv' => 'Ed25519',
            'x' => Base64Url::encode(self::edPublicKey()),
        ];

        if ($kid !== null) {
            $jwk['kid'] = $kid;
        }

        if ($private) {
            $jwk['d'] = Base64Url::encode(substr(self::edSecretKey(), 0, 32));
        }

        return $jwk;
    }

    /**
     * @return array<string, mixed>
     */
    private static function buildRsaJwk(bool $private, ?string $kid): array
    {
        $details = openssl_pkey_get_details(self::rsaPrivateKey());

        if ($details === false || !is_array($details['rsa'] ?? null)) {
            self::fail('Unable to read RSA details');
        }

        $rsa = $details['rsa'];
        $jwk = [
            'kty' => 'RSA',
            'n' => Base64Url::encode((string) $rsa['n']),
            'e' => Base64Url::encode((string) $rsa['e']),
        ];

        if ($kid !== null) {
            $jwk['kid'] = $kid;
        }

        if ($private) {
            $jwk['d'] = Base64Url::encode((string) $rsa['d']);
            $jwk['p'] = Base64Url::encode((string) $rsa['p']);
            $jwk['q'] = Base64Url::encode((string) $rsa['q']);
            $jwk['dp'] = Base64Url::encode((string) $rsa['dmp1']);
            $jwk['dq'] = Base64Url::encode((string) $rsa['dmq1']);
            $jwk['qi'] = Base64Url::encode((string) $rsa['iqmp']);
        }

        return $jwk;
    }

    private static function ensureEdKeys(): void
    {
        if (self::$edSecret === null || self::$edPublic === null) {
            $keyPair = sodium_crypto_sign_keypair();
            self::$edSecret = sodium_crypto_sign_secretkey($keyPair);
            self::$edPublic = sodium_crypto_sign_publickey($keyPair);
        }
    }

    private static function fail(string $message): never
    {
        throw new \RuntimeException($message);
    }
}
