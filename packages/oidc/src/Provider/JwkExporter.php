<?php

declare(strict_types=1);

namespace Renesans\Oidc\Provider;

use JsonException;
use Renesans\Jwt\Base64Url;
use Renesans\Jwt\Key\EcKey;
use Renesans\Jwt\Key\EdDsaKey;
use Renesans\Jwt\Key\HmacKey;
use Renesans\Jwt\Key\KeyInterface;
use Renesans\Jwt\Key\KeySet;
use Renesans\Jwt\Key\RsaKey;
use Renesans\Oidc\Exception\OidcException;

final class JwkExporter
{
    private const EC_SIZES = [
        'P-256' => 32,
        'P-384' => 48,
        'P-521' => 66,
    ];

    /**
     * @var \WeakMap<KeyInterface, array<string, array<string, mixed>>>|null
     */
    private static ?\WeakMap $cache = null;

    /**
     * @return array<string, mixed>
     */
    public static function export(KeyInterface $key, ?string $defaultAlgorithm = null, bool $includeDefaultAlgorithm = true): array
    {
        if ($key instanceof HmacKey) {
            throw new OidcException('Symmetric keys must not be exported to a public JWKS');
        }

        $cacheKey = ($defaultAlgorithm ?? "\0") . ($includeDefaultAlgorithm ? '1' : '0');

        if (self::$cache === null) {
            self::$cache = new \WeakMap();
        }

        $perKey = self::$cache[$key] ?? null;

        if ($perKey !== null && isset($perKey[$cacheKey])) {
            return $perKey[$cacheKey];
        }

        if ($key instanceof RsaKey) {
            $exported = self::exportRsa($key, $defaultAlgorithm, $includeDefaultAlgorithm);
        } elseif ($key instanceof EcKey) {
            $exported = self::exportEc($key, $defaultAlgorithm, $includeDefaultAlgorithm);
        } elseif ($key instanceof EdDsaKey) {
            $exported = self::exportEdDsa($key, $defaultAlgorithm, $includeDefaultAlgorithm);
        } else {
            throw new OidcException('Unsupported key type for JWKS export');
        }

        $perKey ??= [];
        $perKey[$cacheKey] = $exported;
        self::$cache[$key] = $perKey;

        return $exported;
    }

    /**
     * @return array{keys: list<array<string, mixed>>}
     */
    public static function exportKeys(KeyInterface|KeySet $keys, ?string $defaultAlgorithm = null, bool $includeDefaultAlgorithm = true): array
    {
        $list = $keys instanceof KeySet ? $keys->keys() : [$keys];
        $exported = [];

        foreach ($list as $key) {
            $exported[] = self::export($key, $defaultAlgorithm, $includeDefaultAlgorithm);
        }

        return ['keys' => $exported];
    }

    /**
     * @return array<string, mixed>
     */
    private static function exportRsa(RsaKey $key, ?string $defaultAlgorithm, bool $includeDefaultAlgorithm): array
    {
        $details = self::details($key->publicKey());
        $rsa = $details['rsa'] ?? null;

        if (!is_array($rsa) || !isset($rsa['n'], $rsa['e']) || !is_string($rsa['n']) || !is_string($rsa['e'])) {
            throw new OidcException('Unable to read RSA public key parameters');
        }

        $n = Base64Url::encode($rsa['n']);
        $e = Base64Url::encode($rsa['e']);
        $kid = $key->kid() ?? self::thumbprint([
            'e' => $e,
            'kty' => 'RSA',
            'n' => $n,
        ]);

        $algorithm = $key->algorithm();
        $alg = $algorithm !== null
            ? $algorithm->value
            : ($includeDefaultAlgorithm ? ($defaultAlgorithm ?? 'RS256') : null);
        $exported = [
            'kty' => 'RSA',
            'use' => 'sig',
            'kid' => $kid,
            'n' => $n,
            'e' => $e,
        ];

        if ($alg !== null) {
            $exported['alg'] = $alg;
        }

        return $exported;
    }

    /**
     * @return array<string, mixed>
     */
    private static function exportEc(EcKey $key, ?string $defaultAlgorithm, bool $includeDefaultAlgorithm): array
    {
        $curve = $key->curve();
        $size = self::EC_SIZES[$curve] ?? null;

        if ($size === null) {
            throw new OidcException(sprintf('Unsupported EC curve for JWKS export: %s', $curve));
        }

        $details = self::details($key->publicKey());
        $ec = $details['ec'] ?? null;

        if (!is_array($ec) || !isset($ec['x'], $ec['y']) || !is_string($ec['x']) || !is_string($ec['y'])) {
            throw new OidcException('Unable to read EC public key parameters');
        }

        $x = Base64Url::encode(self::coordinate($ec['x'], $size));
        $y = Base64Url::encode(self::coordinate($ec['y'], $size));
        $keyAlgorithm = $key->algorithm();
        $fallbackAlgorithm = $defaultAlgorithm ?? match ($curve) {
            'P-256' => 'ES256',
            'P-384' => 'ES384',
            'P-521' => 'ES512',
            default => 'ES256',
        };
        $alg = $keyAlgorithm !== null
            ? $keyAlgorithm->value
            : ($includeDefaultAlgorithm ? $fallbackAlgorithm : null);
        $kid = $key->kid() ?? self::thumbprint([
            'crv' => $curve,
            'kty' => 'EC',
            'x' => $x,
            'y' => $y,
        ]);
        $exported = [
            'kty' => 'EC',
            'use' => 'sig',
            'kid' => $kid,
            'crv' => $curve,
            'x' => $x,
            'y' => $y,
        ];

        if ($alg !== null) {
            $exported['alg'] = $alg;
        }

        return $exported;
    }

    /**
     * @return array<string, mixed>
     */
    private static function exportEdDsa(EdDsaKey $key, ?string $defaultAlgorithm, bool $includeDefaultAlgorithm): array
    {
        $publicKey = $key->publicKey();
        $x = Base64Url::encode($publicKey);
        $kid = $key->kid() ?? self::thumbprint([
            'crv' => 'Ed25519',
            'kty' => 'OKP',
            'x' => $x,
        ]);

        $algorithm = $key->algorithm();
        $alg = $algorithm !== null
            ? $algorithm->value
            : ($includeDefaultAlgorithm ? ($defaultAlgorithm ?? 'EdDSA') : null);
        $exported = [
            'kty' => 'OKP',
            'use' => 'sig',
            'kid' => $kid,
            'crv' => 'Ed25519',
            'x' => $x,
        ];

        if ($alg !== null) {
            $exported['alg'] = $alg;
        }

        return $exported;
    }

    /**
     * @return array<string, mixed>
     */
    private static function details(\OpenSSLAsymmetricKey $key): array
    {
        $details = openssl_pkey_get_details($key);

        if ($details === false) {
            throw new OidcException('Unable to read public key details');
        }

        $result = [];

        foreach ($details as $name => $value) {
            $result[(string) $name] = $value;
        }

        return $result;
    }

    private static function coordinate(string $value, int $size): string
    {
        $trimmed = ltrim($value, "\x00");

        if (strlen($trimmed) > $size) {
            throw new OidcException('EC public key coordinate exceeds curve size');
        }

        return str_pad($trimmed, $size, "\x00", STR_PAD_LEFT);
    }

    /**
     * @param array<string, string> $members
     */
    private static function thumbprint(array $members): string
    {
        ksort($members);

        try {
            $json = json_encode($members, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } catch (JsonException $exception) {
            throw new OidcException('Unable to compute JWK thumbprint', 0, $exception);
        }

        return Base64Url::encode(hash('sha256', $json, true));
    }
}
