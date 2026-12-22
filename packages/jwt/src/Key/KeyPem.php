<?php

declare(strict_types=1);

namespace Renesans\Jwt\Key;

use OpenSSLAsymmetricKey;
use Renesans\Jwt\Exception\JwtException;

final class KeyPem
{
    public static function isPrivate(OpenSSLAsymmetricKey $key): bool
    {
        return self::exportPrivate($key) !== null;
    }

    public static function exportPrivate(OpenSSLAsymmetricKey $key): ?string
    {
        $output = '';

        // Invalid key/certificate material is expected input; failure is reported via false.
        return @openssl_pkey_export($key, $output) ? $output : null;
    }

    public static function publicFromPrivate(OpenSSLAsymmetricKey $private): OpenSSLAsymmetricKey
    {
        $details = openssl_pkey_get_details($private);

        if ($details === false || !isset($details['key']) || !is_string($details['key'])) {
            throw new JwtException('Unable to extract public key');
        }

        // Invalid key/certificate material is expected input; failure is reported via false.
        $loaded = @openssl_pkey_get_public($details['key']);

        if ($loaded === false) {
            throw new JwtException('Unable to load public key');
        }

        return $loaded;
    }

    public static function loadPrivate(OpenSSLAsymmetricKey|string $key): OpenSSLAsymmetricKey
    {
        if ($key instanceof OpenSSLAsymmetricKey) {
            if (!self::isPrivate($key)) {
                throw new JwtException('Expected a private OpenSSL key');
            }

            return $key;
        }

        // Invalid key/certificate material is expected input; failure is reported via false.
        $loaded = @openssl_pkey_get_private($key);

        if ($loaded === false) {
            throw new JwtException('Unable to load private key');
        }

        return $loaded;
    }

    public static function loadPublic(OpenSSLAsymmetricKey|string $key): OpenSSLAsymmetricKey
    {
        if ($key instanceof OpenSSLAsymmetricKey) {
            if (self::isPrivate($key)) {
                return self::publicFromPrivate($key);
            }

            return $key;
        }

        // Invalid key/certificate material is expected input; failure is reported via false.
        $loaded = @openssl_pkey_get_public($key);

        if ($loaded === false) {
            throw new JwtException('Unable to load public key');
        }

        return $loaded;
    }

    /**
     * @return array<string, mixed>
     */
    public static function details(OpenSSLAsymmetricKey $key): array
    {
        $details = openssl_pkey_get_details($key);

        if ($details === false) {
            throw new JwtException('Unable to read OpenSSL key details');
        }

        $result = [];

        foreach ($details as $name => $value) {
            $result[(string) $name] = $value;
        }

        return $result;
    }

    public static function assertType(OpenSSLAsymmetricKey $key, int $type, string $label): void
    {
        $details = self::details($key);

        if (($details['type'] ?? null) !== $type) {
            throw new JwtException(sprintf('Expected %s key', $label));
        }
    }
}
