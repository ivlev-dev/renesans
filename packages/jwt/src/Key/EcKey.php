<?php

declare(strict_types=1);

namespace Renesans\Jwt\Key;

use OpenSSLAsymmetricKey;
use Renesans\Jwt\Algorithm;
use Renesans\Jwt\Exception\JwtException;
use Renesans\Jwt\Exception\UnsupportedAlgorithmException;

final class EcKey implements KeyInterface
{
    private readonly ?OpenSSLAsymmetricKey $privateKey;

    private readonly OpenSSLAsymmetricKey $publicKey;

    private readonly string $curve;

    public function __construct(
        OpenSSLAsymmetricKey|string $key,
        private readonly ?string $kid = null,
        private readonly ?Algorithm $algorithm = null,
        ?string $curve = null,
    ) {
        if ($algorithm !== null && !$algorithm->isEcdsa()) {
            throw new UnsupportedAlgorithmException(sprintf('Algorithm %s is not an ECDSA algorithm', $algorithm->value));
        }

        if ($key instanceof OpenSSLAsymmetricKey) {
            if (KeyPem::isPrivate($key)) {
                $this->privateKey = $key;
                $this->publicKey = KeyPem::publicFromPrivate($key);
            } else {
                $this->privateKey = null;
                $this->publicKey = $key;
            }
        } else {
            // Invalid key/certificate material is expected input; failure is reported via false.
            $private = @openssl_pkey_get_private($key);

            if ($private !== false) {
                $this->privateKey = $private;
                $this->publicKey = KeyPem::publicFromPrivate($private);
            } else {
                $this->privateKey = null;
                $this->publicKey = KeyPem::loadPublic($key);
            }
        }

        KeyPem::assertType($this->publicKey, OPENSSL_KEYTYPE_EC, 'EC');

        if ($this->privateKey !== null) {
            KeyPem::assertType($this->privateKey, OPENSSL_KEYTYPE_EC, 'EC');
        }

        $detected = self::detectCurve($this->publicKey);
        $this->curve = $curve !== null ? self::normalizeCurve($curve) : $detected;

        if ($curve !== null && $this->curve !== $detected) {
            throw new JwtException('EC key curve does not match declared curve');
        }

        if ($algorithm !== null && $algorithm->curve() !== $this->curve) {
            throw new UnsupportedAlgorithmException(sprintf('Algorithm %s requires curve %s', $algorithm->value, (string) $algorithm->curve()));
        }
    }

    public static function fromPem(OpenSSLAsymmetricKey|string $key, ?string $kid = null, ?Algorithm $algorithm = null, ?string $curve = null): self
    {
        return new self($key, $kid, $algorithm, $curve);
    }

    public function kid(): ?string
    {
        return $this->kid;
    }

    public function algorithm(): ?Algorithm
    {
        return $this->algorithm;
    }

    public function keyType(): string
    {
        return 'EC';
    }

    public function supportsAlgorithm(Algorithm $algorithm): bool
    {
        if ($this->algorithm !== null && $this->algorithm !== $algorithm) {
            return false;
        }

        return $algorithm->isEcdsa() && $algorithm->curve() === $this->curve;
    }

    public function privateKey(): ?OpenSSLAsymmetricKey
    {
        return $this->privateKey;
    }

    public function publicKey(): OpenSSLAsymmetricKey
    {
        return $this->publicKey;
    }

    public function curve(): string
    {
        return $this->curve;
    }

    private static function detectCurve(OpenSSLAsymmetricKey $key): string
    {
        $details = KeyPem::details($key);
        $ec = $details['ec'] ?? null;

        if (!is_array($ec) || !isset($ec['curve_name']) || !is_string($ec['curve_name'])) {
            throw new JwtException('Unable to determine EC curve');
        }

        return self::fromOpenSslCurve($ec['curve_name']);
    }

    private static function fromOpenSslCurve(string $name): string
    {
        return match ($name) {
            'prime256v1' => 'P-256',
            'secp384r1' => 'P-384',
            'secp521r1' => 'P-521',
            default => throw new UnsupportedAlgorithmException(sprintf('Unsupported EC curve: %s', $name)),
        };
    }

    private static function normalizeCurve(string $curve): string
    {
        return match ($curve) {
            'P-256', 'prime256v1' => 'P-256',
            'P-384', 'secp384r1' => 'P-384',
            'P-521', 'secp521r1' => 'P-521',
            default => throw new UnsupportedAlgorithmException(sprintf('Unsupported EC curve: %s', $curve)),
        };
    }
}
