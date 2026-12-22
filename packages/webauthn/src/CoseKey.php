<?php

declare(strict_types=1);

namespace Renesans\WebAuthn;

use InvalidArgumentException;
use OpenSSLAsymmetricKey;
use Renesans\WebAuthn\Internal\Base64Url;
use Renesans\WebAuthn\Internal\Der;

final class CoseKey
{
    private const MAX_CACHED_KEYS = 128;

    private static ?CborDecoder $decoder = null;

    private static ?CborEncoder $encoder = null;

    /**
     * @var array<string, OpenSSLAsymmetricKey>
     */
    private static array $validatedPublicKeys = [];

    /**
     * @var array<int, int|string>
     */
    private readonly array $map;

    private ?string $cborCache = null;

    private ?string $base64UrlCache = null;

    /**
     * @param array<int, int|string> $map
     */
    private function __construct(
        private readonly int $kty,
        private readonly int $alg,
        private readonly ?int $crv,
        array $map,
        private readonly string $pem,
        private readonly ?string $ed25519PublicKey,
        private readonly ?OpenSSLAsymmetricKey $publicKey,
    ) {
        $this->map = $map;
    }

    public static function fromCbor(string $cbor): self
    {
        try {
            $decoder = self::$decoder ??= new CborDecoder(maxDepth: 16, maxBytes: 65536);
            $map = $decoder->decode($cbor);
        } catch (CborException $exception) {
            throw new CoseException('COSE key is not valid CBOR: ' . $exception->getMessage(), 0, $exception);
        }

        if (!is_array($map)) {
            throw new CoseException('COSE key must be a CBOR map.');
        }

        return self::fromArray($map);
    }

    public static function fromBase64Url(string $encoded): self
    {
        try {
            $cbor = Base64Url::decode($encoded);
        } catch (InvalidArgumentException $exception) {
            throw new CoseException('COSE key is not valid base64url.', 0, $exception);
        }

        return self::fromCbor($cbor);
    }

    /**
     * @param array<mixed, mixed> $map
     */
    public static function fromArray(array $map): self
    {
        $kty = self::requireInt($map, 1, 'kty');
        $alg = self::requireInt($map, 3, 'alg');
        $spec = self::spec($alg);

        if ($kty !== $spec['kty']) {
            throw new CoseException('COSE key type does not match the algorithm.');
        }

        if ($kty === 2) {
            $crv = self::requireInt($map, -1, 'crv');

            if ($spec['crv'] === null || $crv !== $spec['crv'] || $spec['length'] === null) {
                throw new CoseException('EC curve does not match the COSE algorithm.');
            }

            $x = self::requireBytes($map, -2, 'x');
            $y = self::requireBytes($map, -3, 'y');

            if (strlen($x) !== $spec['length'] || strlen($y) !== $spec['length']) {
                throw new CoseException('EC coordinates have an invalid length.');
            }

            $point = "\x04" . $x . $y;
            $pem = Der::ecPublicKeyPem($crv, $point);
            $publicKey = self::validateEcPublicKey($pem, $crv);

            return new self(
                $kty,
                $alg,
                $crv,
                [1 => 2, 3 => $alg, -1 => $crv, -2 => $x, -3 => $y],
                $pem,
                null,
                $publicKey,
            );
        }

        if ($kty === 1) {
            $crv = self::requireInt($map, -1, 'crv');

            if ($crv !== 6 || $spec['crv'] !== 6) {
                throw new CoseException('OKP keys support only the Ed25519 curve.');
            }

            $x = self::requireBytes($map, -2, 'x');

            if (strlen($x) !== 32) {
                throw new CoseException('Ed25519 public keys must be exactly 32 bytes.');
            }

            $pem = Der::ed25519PublicKeyPem($x);
            $publicKey = self::validateEd25519PublicKey($pem);

            return new self(
                $kty,
                $alg,
                $crv,
                [1 => 1, 3 => $alg, -1 => $crv, -2 => $x],
                $pem,
                $x,
                $publicKey,
            );
        }

        if ($kty === 3) {
            $modulus = ltrim(self::requireBytes($map, -1, 'n'), "\x00");
            $exponent = ltrim(self::requireBytes($map, -2, 'e'), "\x00");

            if ($modulus === '' || $exponent === '') {
                throw new CoseException('RSA modulus and exponent must be non-empty.');
            }

            if (strlen($modulus) < 256 || strlen($modulus) > 1024) {
                throw new CoseException('RSA modulus must be between 2048 and 8192 bits.');
            }

            if ((ord($modulus[strlen($modulus) - 1]) & 1) !== 1) {
                throw new CoseException('RSA modulus must be odd.');
            }

            $bits = (strlen($modulus) - 1) * 8 + strlen(decbin(ord($modulus[0])));

            if ($bits < 2048 || $bits > 8192) {
                throw new CoseException('RSA modulus must be between 2048 and 8192 bits.');
            }

            if (strlen($exponent) > 4) {
                throw new CoseException('RSA exponent is too large.');
            }

            $exponentParts = unpack('Nvalue', str_pad($exponent, 4, "\x00", STR_PAD_LEFT));
            $exponentValue = $exponentParts === false ? 0 : (int) $exponentParts['value'];

            if ($exponentValue < 3 || ($exponentValue & 1) === 0) {
                throw new CoseException('RSA exponent must be an odd integer of at least 3.');
            }

            $pem = Der::rsaPublicKeyPem($modulus, $exponent);
            $publicKey = self::validateRsaPublicKey($pem);

            return new self(
                $kty,
                $alg,
                null,
                [1 => 3, 3 => $alg, -1 => $modulus, -2 => $exponent],
                $pem,
                null,
                $publicKey,
            );
        }

        throw new CoseException('Unsupported COSE key type.');
    }

    public static function isSupportedAlgorithm(int $alg): bool
    {
        return match ($alg) {
            -7, -35, -36, -8, -257, -258, -259 => true,
            default => false,
        };
    }

    public static function opensslAlgorithm(int $alg): ?int
    {
        return match ($alg) {
            -7, -257 => OPENSSL_ALGO_SHA256,
            -35, -258 => OPENSSL_ALGO_SHA384,
            -36, -259 => OPENSSL_ALGO_SHA512,
            default => null,
        };
    }

    public function kty(): int
    {
        return $this->kty;
    }

    public function alg(): int
    {
        return $this->alg;
    }

    public function crv(): ?int
    {
        return $this->crv;
    }

    /**
     * @return array<int, int|string>
     */
    public function toArray(): array
    {
        return $this->map;
    }

    public function toCbor(): string
    {
        if ($this->cborCache !== null) {
            return $this->cborCache;
        }

        $entries = [];

        foreach ($this->map as $label => $value) {
            $entries[$label] = is_string($value) ? new CborByteString($value) : $value;
        }

        $encoder = self::$encoder ??= new CborEncoder();

        return $this->cborCache = $encoder->encode(new CborMap($entries));
    }

    public function toBase64Url(): string
    {
        if ($this->base64UrlCache !== null) {
            return $this->base64UrlCache;
        }

        return $this->base64UrlCache = Base64Url::encode($this->toCbor());
    }

    public function publicKeyPem(): string
    {
        return $this->pem;
    }

    public function verify(string $signature, string $data): bool
    {
        if ($signature === '') {
            return false;
        }

        if ($this->ed25519PublicKey !== null) {
            $ed25519PublicKey = $this->ed25519PublicKey;

            if ($ed25519PublicKey === '' || strlen($signature) !== 64) {
                return false;
            }

            return sodium_crypto_sign_verify_detached($signature, $data, $ed25519PublicKey);
        }

        $algorithm = self::opensslAlgorithm($this->alg);

        if ($algorithm === null) {
            return false;
        }

        // Invalid key/certificate material is expected input; failure is reported via false.
        $key = $this->publicKey ?? @openssl_pkey_get_public($this->pem);

        if (!$key instanceof OpenSSLAsymmetricKey) {
            return false;
        }

        // Invalid key/certificate material is expected input; failure is reported via false.
        $result = @openssl_verify($data, $signature, $key, $algorithm);

        return $result === 1;
    }

    /**
     * @return array{kty: int, crv: ?int, length: ?int}
     */
    private static function spec(int $alg): array
    {
        return match ($alg) {
            -7 => ['kty' => 2, 'crv' => 1, 'length' => 32],
            -35 => ['kty' => 2, 'crv' => 2, 'length' => 48],
            -36 => ['kty' => 2, 'crv' => 3, 'length' => 66],
            -8 => ['kty' => 1, 'crv' => 6, 'length' => 32],
            -257, -258, -259 => ['kty' => 3, 'crv' => null, 'length' => null],
            default => throw new CoseException('Unsupported COSE algorithm: ' . $alg . '.'),
        };
    }

    /**
     * @param array<mixed, mixed> $map
     */
    private static function requireInt(array $map, int $label, string $name): int
    {
        if (!array_key_exists($label, $map) || !is_int($map[$label])) {
            throw new CoseException('COSE key label ' . $name . ' is missing or not an integer.');
        }

        return $map[$label];
    }

    /**
     * @param array<mixed, mixed> $map
     */
    private static function requireBytes(array $map, int $label, string $name): string
    {
        if (!array_key_exists($label, $map) || !is_string($map[$label])) {
            throw new CoseException('COSE key label ' . $name . ' is missing or not a byte string.');
        }

        return $map[$label];
    }

    private static function validateEcPublicKey(string $pem, int $crv): OpenSSLAsymmetricKey
    {
        $cacheKey = 'ec:' . $crv . ':' . $pem;
        $cached = self::$validatedPublicKeys[$cacheKey] ?? null;

        if ($cached instanceof OpenSSLAsymmetricKey) {
            return $cached;
        }

        // Invalid key/certificate material is expected input; failure is reported via false.
        $key = @openssl_pkey_get_public($pem);

        if (!$key instanceof OpenSSLAsymmetricKey) {
            throw new CoseException('EC public key is invalid or not on the expected curve.');
        }

        $details = openssl_pkey_get_details($key);

        if ($details === false || ($details['type'] ?? null) !== OPENSSL_KEYTYPE_EC) {
            throw new CoseException('OpenSSL did not recognize an EC public key.');
        }

        $ec = $details['ec'] ?? null;
        $expected = match ($crv) {
            1 => 'prime256v1',
            2 => 'secp384r1',
            3 => 'secp521r1',
            default => throw new CoseException('Unsupported EC curve.'),
        };

        if (!is_array($ec) || ($ec['curve_name'] ?? null) !== $expected) {
            throw new CoseException('EC public key is not on the expected curve.');
        }

        return self::cacheValidatedKey($cacheKey, $key);
    }

    private static function validateRsaPublicKey(string $pem): OpenSSLAsymmetricKey
    {
        $cacheKey = 'rsa:' . $pem;
        $cached = self::$validatedPublicKeys[$cacheKey] ?? null;

        if ($cached instanceof OpenSSLAsymmetricKey) {
            return $cached;
        }

        // Invalid key/certificate material is expected input; failure is reported via false.
        $key = @openssl_pkey_get_public($pem);

        if (!$key instanceof OpenSSLAsymmetricKey) {
            throw new CoseException('RSA public key is invalid.');
        }

        $details = openssl_pkey_get_details($key);

        if ($details === false || ($details['type'] ?? null) !== OPENSSL_KEYTYPE_RSA) {
            throw new CoseException('OpenSSL did not recognize an RSA public key.');
        }

        $bits = $details['bits'] ?? null;

        if (!is_int($bits) || $bits < 2048 || $bits > 8192) {
            throw new CoseException('RSA key size is outside the allowed range.');
        }

        return self::cacheValidatedKey($cacheKey, $key);
    }

    private static function validateEd25519PublicKey(string $pem): OpenSSLAsymmetricKey
    {
        $cacheKey = 'ed:' . $pem;
        $cached = self::$validatedPublicKeys[$cacheKey] ?? null;

        if ($cached instanceof OpenSSLAsymmetricKey) {
            return $cached;
        }

        // Invalid key/certificate material is expected input; failure is reported via false.
        $key = @openssl_pkey_get_public($pem);

        if (!$key instanceof OpenSSLAsymmetricKey) {
            throw new CoseException('Ed25519 public key is invalid.');
        }

        $details = openssl_pkey_get_details($key);

        if ($details === false || ($details['type'] ?? null) !== OPENSSL_KEYTYPE_ED25519) {
            throw new CoseException('OpenSSL did not recognize an Ed25519 public key.');
        }

        return self::cacheValidatedKey($cacheKey, $key);
    }

    private static function cacheValidatedKey(string $cacheKey, OpenSSLAsymmetricKey $key): OpenSSLAsymmetricKey
    {
        if (count(self::$validatedPublicKeys) >= self::MAX_CACHED_KEYS) {
            unset(self::$validatedPublicKeys[array_key_first(self::$validatedPublicKeys)]);
        }

        self::$validatedPublicKeys[$cacheKey] = $key;

        return $key;
    }
}
