<?php

declare(strict_types=1);

namespace Renesans\Jwt\Key;

use JsonException;
use Renesans\Jwt\Algorithm;
use Renesans\Jwt\Base64Url;
use Renesans\Jwt\Exception\InvalidTokenException;
use Renesans\Jwt\Exception\UnsupportedAlgorithmException;

final class JwkSet
{
    private const OID_RSA_ENCRYPTION = '1.2.840.113549.1.1.1';
    private const OID_EC_PUBLIC_KEY = '1.2.840.10045.2.1';
    private const CURVE_OIDS = [
        'P-256' => '1.2.840.10045.3.1.7',
        'P-384' => '1.3.132.0.34',
        'P-521' => '1.3.132.0.35',
    ];
    private const CURVE_SIZES = [
        'P-256' => 32,
        'P-384' => 48,
        'P-521' => 66,
    ];

    /**
     * @var list<KeyInterface>
     */
    private readonly array $keys;

    /**
     * @param iterable<KeyInterface> $keys
     */
    public function __construct(iterable $keys = [])
    {
        $list = [];

        foreach ($keys as $key) {
            $list[] = $key;
        }

        $this->keys = $list;
    }

    public static function fromJson(string $json): self
    {
        try {
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidTokenException('Invalid JWKS JSON', 0, $exception);
        }

        if (!is_array($decoded)) {
            throw new InvalidTokenException('JWKS must be a JSON object');
        }

        /** @var array<array-key, mixed> $decoded */
        return self::fromArray($decoded);
    }

    /**
     * @param array<array-key, mixed> $jwks
     */
    public static function fromArray(array $jwks): self
    {
        if (array_key_exists('keys', $jwks)) {
            $entries = $jwks['keys'];

            if (!is_array($entries)) {
                throw new InvalidTokenException('JWKS "keys" member must be an array');
            }
        } else {
            $entries = $jwks;
        }

        $keys = [];

        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                throw new InvalidTokenException('JWK entry must be an object');
            }

            if (array_key_exists('use', $entry) && $entry['use'] !== null) {
                if (!is_string($entry['use']) || $entry['use'] === '') {
                    throw new InvalidTokenException('JWK member "use" must be a non-empty string');
                }

                if ($entry['use'] !== 'sig') {
                    continue;
                }
            }

            try {
                /** @var array<array-key, mixed> $entry */
                $keys[] = self::parseKey($entry);
            } catch (UnsupportedAlgorithmException) {
                continue;
            }
        }

        return new self($keys);
    }

    /**
     * @param string|array<array-key, mixed> $jwks
     */
    public static function fromJwks(string|array $jwks): self
    {
        if (is_string($jwks)) {
            return self::fromJson($jwks);
        }

        /** @var array<array-key, mixed> $jwks */
        return self::fromArray($jwks);
    }

    /**
     * @return list<KeyInterface>
     */
    public function keys(): array
    {
        return $this->keys;
    }

    public function toKeySet(): KeySet
    {
        return new KeySet($this->keys);
    }

    /**
     * @param array<array-key, mixed> $jwk
     */
    private static function parseKey(array $jwk): KeyInterface
    {
        $kty = self::requiredString($jwk, 'kty');
        $kid = self::optionalString($jwk, 'kid');
        $use = self::optionalString($jwk, 'use');

        if ($use !== null && $use !== 'sig') {
            throw new InvalidTokenException(sprintf('Unsupported JWK use: %s', $use));
        }

        $algorithm = null;
        $algName = self::optionalString($jwk, 'alg');

        if ($algName !== null) {
            $algorithm = Algorithm::tryFrom($algName);

            if ($algorithm === null) {
                throw new UnsupportedAlgorithmException(sprintf('Unsupported JWK algorithm: %s', $algName));
            }
        }

        return match ($kty) {
            'RSA' => self::parseRsa($jwk, $kid, $algorithm),
            'EC' => self::parseEc($jwk, $kid, $algorithm),
            'OKP' => self::parseOkp($jwk, $kid, $algorithm),
            default => throw new UnsupportedAlgorithmException(sprintf('Unsupported JWK kty: %s', $kty)),
        };
    }

    /**
     * @param array<array-key, mixed> $jwk
     */
    private static function parseRsa(array $jwk, ?string $kid, ?Algorithm $algorithm): RsaKey
    {
        if ($algorithm !== null && !$algorithm->isRsa()) {
            throw new UnsupportedAlgorithmException(sprintf('Algorithm %s is not compatible with RSA key', $algorithm->value));
        }

        $n = self::requiredBytes($jwk, 'n');
        $trimmedN = ltrim($n, "\x00");

        if ($trimmedN === '') {
            throw new InvalidTokenException('RSA JWK modulus must not be zero');
        }

        $modulusBits = (strlen($trimmedN) - 1) * 8 + strlen(decbin(ord($trimmedN[0])));

        if ($modulusBits < 2048) {
            throw new InvalidTokenException('RSA JWK modulus must be at least 2048 bits');
        }

        $e = self::requiredBytes($jwk, 'e');
        $d = self::optionalBytes($jwk, 'd');

        if ($d !== null) {
            $p = self::optionalBytes($jwk, 'p');
            $q = self::optionalBytes($jwk, 'q');
            $dp = self::optionalBytes($jwk, 'dp');
            $dq = self::optionalBytes($jwk, 'dq');
            $qi = self::optionalBytes($jwk, 'qi');

            if ($p === null || $q === null || $dp === null || $dq === null || $qi === null) {
                throw new InvalidTokenException('RSA private JWK requires CRT parameters p, q, dp, dq, qi');
            }

            $der = Asn1::sequence(
                Asn1::integerValue(0)
                . Asn1::integer($n)
                . Asn1::integer($e)
                . Asn1::integer($d)
                . Asn1::integer($p)
                . Asn1::integer($q)
                . Asn1::integer($dp)
                . Asn1::integer($dq)
                . Asn1::integer($qi),
            );

            return new RsaKey(Asn1::pem('RSA PRIVATE KEY', $der), $kid, $algorithm);
        }

        $publicDer = Asn1::sequence(Asn1::integer($n) . Asn1::integer($e));
        $spki = Asn1::sequence(
            Asn1::sequence(Asn1::oid(self::OID_RSA_ENCRYPTION) . Asn1::nullValue())
            . Asn1::bitString($publicDer),
        );

        return new RsaKey(Asn1::pem('PUBLIC KEY', $spki), $kid, $algorithm);
    }

    /**
     * @param array<array-key, mixed> $jwk
     */
    private static function parseEc(array $jwk, ?string $kid, ?Algorithm $algorithm): EcKey
    {
        $crv = self::requiredString($jwk, 'crv');

        if (!isset(self::CURVE_OIDS[$crv], self::CURVE_SIZES[$crv])) {
            throw new UnsupportedAlgorithmException(sprintf('Unsupported EC curve: %s', $crv));
        }

        if ($algorithm !== null && (!$algorithm->isEcdsa() || $algorithm->curve() !== $crv)) {
            throw new UnsupportedAlgorithmException(sprintf('Algorithm %s is not compatible with curve %s', $algorithm->value, $crv));
        }

        $size = self::CURVE_SIZES[$crv];
        $x = self::coordinate($jwk, 'x', $size);
        $y = self::coordinate($jwk, 'y', $size);
        $point = "\x04" . $x . $y;
        $curveOid = Asn1::oid(self::CURVE_OIDS[$crv]);
        $d = self::optionalBytes($jwk, 'd');

        if ($d !== null) {
            if (strlen($d) > $size) {
                throw new InvalidTokenException('EC private scalar is too long');
            }

            $d = str_pad($d, $size, "\x00", STR_PAD_LEFT);
            $der = Asn1::sequence(
                Asn1::integerValue(1)
                . Asn1::octetString($d)
                . Asn1::context(0, $curveOid)
                . Asn1::context(1, Asn1::bitString($point)),
            );

            return new EcKey(Asn1::pem('EC PRIVATE KEY', $der), $kid, $algorithm, $crv);
        }

        $spki = Asn1::sequence(
            Asn1::sequence(Asn1::oid(self::OID_EC_PUBLIC_KEY) . $curveOid)
            . Asn1::bitString($point),
        );

        return new EcKey(Asn1::pem('PUBLIC KEY', $spki), $kid, $algorithm, $crv);
    }

    /**
     * @param array<array-key, mixed> $jwk
     */
    private static function parseOkp(array $jwk, ?string $kid, ?Algorithm $algorithm): EdDsaKey
    {
        $crv = self::requiredString($jwk, 'crv');

        if ($crv !== 'Ed25519') {
            throw new UnsupportedAlgorithmException(sprintf('Unsupported OKP curve: %s', $crv));
        }

        if ($algorithm !== null && !$algorithm->isEdDsa()) {
            throw new UnsupportedAlgorithmException(sprintf('Algorithm %s is not compatible with OKP key', $algorithm->value));
        }

        $x = self::requiredBytes($jwk, 'x');

        if (strlen($x) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            throw new InvalidTokenException('Ed25519 JWK "x" must be 32 bytes');
        }

        $d = self::optionalBytes($jwk, 'd');

        if ($d === null) {
            return EdDsaKey::fromPublic($x, $kid, $algorithm);
        }

        if (strlen($d) !== SODIUM_CRYPTO_SIGN_SEEDBYTES) {
            throw new InvalidTokenException('Ed25519 JWK "d" must be a 32 byte seed');
        }

        $key = EdDsaKey::fromSeed($d, $kid, $algorithm);

        if (!hash_equals($key->publicKey(), $x)) {
            throw new InvalidTokenException('Ed25519 JWK public key does not match seed');
        }

        return $key;
    }

    /**
     * @param array<array-key, mixed> $jwk
     */
    private static function requiredString(array $jwk, string $name): string
    {
        $value = self::optionalString($jwk, $name);

        if ($value === null) {
            throw new InvalidTokenException(sprintf('Missing JWK member "%s"', $name));
        }

        return $value;
    }

    /**
     * @param array<array-key, mixed> $jwk
     */
    private static function optionalString(array $jwk, string $name): ?string
    {
        if (!array_key_exists($name, $jwk) || $jwk[$name] === null) {
            return null;
        }

        if (!is_string($jwk[$name]) || $jwk[$name] === '') {
            throw new InvalidTokenException(sprintf('JWK member "%s" must be a non-empty string', $name));
        }

        return $jwk[$name];
    }

    /**
     * @param array<array-key, mixed> $jwk
     */
    private static function requiredBytes(array $jwk, string $name): string
    {
        $value = self::optionalBytes($jwk, $name);

        if ($value === null) {
            throw new InvalidTokenException(sprintf('Missing JWK member "%s"', $name));
        }

        return $value;
    }

    /**
     * @param array<array-key, mixed> $jwk
     */
    private static function optionalBytes(array $jwk, string $name): ?string
    {
        if (!array_key_exists($name, $jwk) || $jwk[$name] === null) {
            return null;
        }

        if (!is_string($jwk[$name]) || $jwk[$name] === '') {
            throw new InvalidTokenException(sprintf('JWK member "%s" must be a non-empty base64url string', $name));
        }

        return Base64Url::decode($jwk[$name]);
    }

    /**
     * @param array<array-key, mixed> $jwk
     */
    private static function coordinate(array $jwk, string $name, int $size): string
    {
        $value = self::requiredBytes($jwk, $name);

        if (strlen($value) > $size) {
            throw new InvalidTokenException(sprintf('EC JWK member "%s" is too long', $name));
        }

        return str_pad($value, $size, "\x00", STR_PAD_LEFT);
    }
}
