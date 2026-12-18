<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Client;

use JsonException;
use OpenSSLAsymmetricKey;
use Renesans\Jwt\Algorithm;
use Renesans\Jwt\Base64Url;
use Renesans\Jwt\Key\DerSignature;
use Renesans\Jwt\Key\EdDsaKey;
use Renesans\Jwt\Key\EcKey;
use Renesans\Jwt\Key\HmacKey;
use Renesans\Jwt\Key\KeyInterface;
use Renesans\Jwt\Key\RsaKey;
use Renesans\OAuth2\Client\Exception\InvalidConfigurationException;

final class DpopProofBuilder
{
    private const EC_SIZES = [
        'P-256' => 32,
        'P-384' => 48,
        'P-521' => 66,
    ];

    /**
     * @var array<string, mixed>
     */
    private readonly array $jwk;

    private readonly Algorithm $algorithm;

    private readonly string $headerSegment;

    private readonly string $hashAlgorithm;

    private readonly ?int $opensslAlgorithm;

    private readonly ?int $partLength;

    private readonly ?OpenSSLAsymmetricKey $privateKey;

    private readonly ?string $edSecret;

    private readonly string $keyType;

    private ?string $cachedThumbprint = null;

    private ?string $lastHtuUrl = null;

    private ?string $lastHtu = null;

    private ?string $lastAccessToken = null;

    private ?string $lastAth = null;

    public function __construct(
        private readonly KeyInterface $key,
        ?Algorithm $algorithm = null,
    ) {
        if ($key instanceof HmacKey) {
            throw new InvalidConfigurationException('DPoP requires an asymmetric key');
        }

        $resolved = $algorithm ?? $key->algorithm() ?? self::defaultAlgorithm($key);

        if ($resolved === null || $resolved->isHmac() || !$resolved->isAsymmetric()) {
            throw new InvalidConfigurationException('DPoP requires an asymmetric signing algorithm');
        }

        if (!$key->supportsAlgorithm($resolved)) {
            throw new InvalidConfigurationException('DPoP key does not support the selected algorithm');
        }

        $this->algorithm = $resolved;
        $this->jwk = self::exportJwk($key);
        $this->hashAlgorithm = $resolved->hashAlgorithm();
        $this->opensslAlgorithm = $resolved->opensslAlgorithm();
        $this->partLength = $resolved->ecdsaPartLength();

        if ($key instanceof RsaKey) {
            $this->keyType = 'RSA';
            $this->privateKey = $key->privateKey();
            $this->edSecret = null;
        } elseif ($key instanceof EcKey) {
            $this->keyType = 'EC';
            $this->privateKey = $key->privateKey();
            $this->edSecret = null;
        } elseif ($key instanceof EdDsaKey) {
            $this->keyType = 'EdDSA';
            $this->privateKey = null;
            $this->edSecret = $key->secretKey();
        } else {
            $this->keyType = 'unknown';
            $this->privateKey = null;
            $this->edSecret = null;
        }

        try {
            $this->headerSegment = Base64Url::encode(json_encode([
                'typ' => 'dpop+jwt',
                'alg' => $resolved->value,
                'jwk' => $this->jwk,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        } catch (JsonException $exception) {
            throw new InvalidConfigurationException('Unable to encode DPoP proof', 0, $exception);
        }
    }

    public function algorithm(): Algorithm
    {
        return $this->algorithm;
    }

    /**
     * @return array<string, mixed>
     */
    public function jwk(): array
    {
        return $this->jwk;
    }

    public function thumbprint(): string
    {
        if ($this->cachedThumbprint !== null) {
            return $this->cachedThumbprint;
        }

        $kty = $this->jwk['kty'] ?? '';
        $members = match ($kty) {
            'RSA' => [
                'e' => $this->jwk['e'] ?? '',
                'kty' => 'RSA',
                'n' => $this->jwk['n'] ?? '',
            ],
            'EC' => [
                'crv' => $this->jwk['crv'] ?? '',
                'kty' => 'EC',
                'x' => $this->jwk['x'] ?? '',
                'y' => $this->jwk['y'] ?? '',
            ],
            'OKP' => [
                'crv' => $this->jwk['crv'] ?? '',
                'kty' => 'OKP',
                'x' => $this->jwk['x'] ?? '',
            ],
            default => throw new InvalidConfigurationException('Unsupported DPoP key type'),
        };

        $normalized = [];

        foreach ($members as $name => $value) {
            if (!is_string($value) || $value === '') {
                throw new InvalidConfigurationException('Invalid DPoP JWK member');
            }

            $normalized[$name] = $value;
        }

        ksort($normalized);

        try {
            $json = json_encode($normalized, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } catch (JsonException $exception) {
            throw new InvalidConfigurationException('Unable to compute DPoP key thumbprint', 0, $exception);
        }

        return $this->cachedThumbprint = Base64Url::encode(hash('sha256', $json, true));
    }

    public function build(
        string $method,
        string $url,
        ?string $accessToken = null,
        ?string $nonce = null,
        ?int $now = null,
        ?string $jti = null,
    ): string {
        $method = strtoupper(trim($method));

        if ($method === '') {
            throw new InvalidConfigurationException('DPoP proof requires an HTTP method');
        }

        if ($this->lastHtuUrl === $url && $this->lastHtu !== null) {
            $htu = $this->lastHtu;
        } else {
            $htu = self::normalizeHtu($url);

            if ($htu === null) {
                throw new InvalidConfigurationException('DPoP proof requires an absolute HTTP(S) URL');
            }

            $this->lastHtuUrl = $url;
            $this->lastHtu = $htu;
        }

        $issuedAt = $now ?? time();
        $claims = [
            'jti' => $jti ?? Pkce::base64UrlEncode(random_bytes(16)),
            'htm' => $method,
            'htu' => $htu,
            'iat' => $issuedAt,
        ];

        if ($accessToken !== null && $accessToken !== '') {
            if ($this->lastAccessToken === $accessToken && $this->lastAth !== null) {
                $claims['ath'] = $this->lastAth;
            } else {
                $digest = hash($this->hashAlgorithm, $accessToken, true);
                $ath = Base64Url::encode(substr($digest, 0, intdiv(strlen($digest), 2)));
                $this->lastAccessToken = $accessToken;
                $this->lastAth = $ath;
                $claims['ath'] = $ath;
            }
        }

        if ($nonce !== null && $nonce !== '') {
            $claims['nonce'] = $nonce;
        }

        try {
            $claimsSegment = Base64Url::encode(json_encode(
                $claims,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            ));
        } catch (JsonException $exception) {
            throw new InvalidConfigurationException('Unable to encode DPoP proof', 0, $exception);
        }

        $signingInput = $this->headerSegment . '.' . $claimsSegment;
        $signature = $this->sign($signingInput);

        return $signingInput . '.' . Base64Url::encode($signature);
    }

    public static function normalizeHtu(string $url): ?string
    {
        if ($url === '' || strpbrk($url, " \t\r\n\f\v") !== false) {
            return null;
        }

        $parts = parse_url($url);

        if (!is_array($parts)) {
            return null;
        }

        $scheme = isset($parts['scheme']) ? strtolower((string) $parts['scheme']) : '';
        $host = isset($parts['host']) ? strtolower((string) $parts['host']) : '';

        if (($scheme !== 'http' && $scheme !== 'https') || $host === '') {
            return null;
        }

        $port = isset($parts['port']) ? (int) $parts['port'] : null;

        if (($scheme === 'http' && $port === 80) || ($scheme === 'https' && $port === 443)) {
            $port = null;
        }

        $hostPart = str_contains($host, ':') ? '[' . trim($host, '[]') . ']' : $host;
        $path = isset($parts['path']) && $parts['path'] !== '' ? $parts['path'] : '/';

        return $scheme . '://' . $hostPart . ($port !== null ? ':' . $port : '') . $path;
    }

    private function sign(string $input): string
    {
        if ($this->keyType === 'RSA') {
            if ($this->privateKey === null) {
                throw new InvalidConfigurationException('DPoP RSA key has no private part');
            }

            if ($this->opensslAlgorithm === null) {
                throw new InvalidConfigurationException('Unsupported DPoP RSA algorithm');
            }

            $signature = '';

            if (!openssl_sign($input, $signature, $this->privateKey, $this->opensslAlgorithm)) {
                throw new InvalidConfigurationException('Unable to sign DPoP proof');
            }

            return $signature;
        }

        if ($this->keyType === 'EC') {
            if ($this->privateKey === null) {
                throw new InvalidConfigurationException('DPoP EC key has no private part');
            }

            if ($this->opensslAlgorithm === null || $this->partLength === null) {
                throw new InvalidConfigurationException('Unsupported DPoP EC algorithm');
            }

            $derSignature = '';

            if (!openssl_sign($input, $derSignature, $this->privateKey, $this->opensslAlgorithm)) {
                throw new InvalidConfigurationException('Unable to sign DPoP proof');
            }

            return DerSignature::derToRaw($derSignature, $this->partLength);
        }

        if ($this->keyType === 'EdDSA') {
            if ($this->edSecret === null || $this->edSecret === '') {
                throw new InvalidConfigurationException('DPoP Ed25519 key has no private part');
            }

            return sodium_crypto_sign_detached($input, $this->edSecret);
        }

        throw new InvalidConfigurationException('Unsupported DPoP key type');
    }

    private static function defaultAlgorithm(KeyInterface $key): ?Algorithm
    {
        if ($key instanceof RsaKey) {
            return Algorithm::RS256;
        }

        if ($key instanceof EcKey) {
            return match ($key->curve()) {
                'P-256' => Algorithm::ES256,
                'P-384' => Algorithm::ES384,
                'P-521' => Algorithm::ES512,
                default => null,
            };
        }

        if ($key instanceof EdDsaKey) {
            return Algorithm::EdDSA;
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private static function exportJwk(KeyInterface $key): array
    {
        if ($key instanceof RsaKey) {
            $details = openssl_pkey_get_details($key->publicKey());
            $rsa = is_array($details) ? ($details['rsa'] ?? null) : null;

            if (!is_array($rsa) || !isset($rsa['n'], $rsa['e']) || !is_string($rsa['n']) || !is_string($rsa['e'])) {
                throw new InvalidConfigurationException('Unable to export DPoP RSA key');
            }

            return [
                'kty' => 'RSA',
                'n' => Base64Url::encode($rsa['n']),
                'e' => Base64Url::encode($rsa['e']),
            ];
        }

        if ($key instanceof EcKey) {
            $details = openssl_pkey_get_details($key->publicKey());
            $ec = is_array($details) ? ($details['ec'] ?? null) : null;

            if (!is_array($ec) || !isset($ec['x'], $ec['y']) || !is_string($ec['x']) || !is_string($ec['y'])) {
                throw new InvalidConfigurationException('Unable to export DPoP EC key');
            }

            $curve = $key->curve();
            $size = self::EC_SIZES[$curve] ?? null;

            if ($size === null) {
                throw new InvalidConfigurationException('Unsupported DPoP EC curve');
            }

            return [
                'kty' => 'EC',
                'crv' => $curve,
                'x' => Base64Url::encode(self::coordinate($ec['x'], $size)),
                'y' => Base64Url::encode(self::coordinate($ec['y'], $size)),
            ];
        }

        if ($key instanceof EdDsaKey) {
            return [
                'kty' => 'OKP',
                'crv' => 'Ed25519',
                'x' => Base64Url::encode($key->publicKey()),
            ];
        }

        throw new InvalidConfigurationException('Unsupported DPoP key type');
    }

    private static function coordinate(string $value, int $size): string
    {
        $trimmed = ltrim($value, "\x00");

        if (strlen($trimmed) > $size) {
            throw new InvalidConfigurationException('EC public key coordinate exceeds curve size');
        }

        return str_pad($trimmed, $size, "\x00", STR_PAD_LEFT);
    }
}
