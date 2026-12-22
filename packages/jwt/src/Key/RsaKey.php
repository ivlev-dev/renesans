<?php

declare(strict_types=1);

namespace Renesans\Jwt\Key;

use OpenSSLAsymmetricKey;
use Renesans\Jwt\Algorithm;
use Renesans\Jwt\Exception\JwtException;
use Renesans\Jwt\Exception\UnsupportedAlgorithmException;

final class RsaKey implements KeyInterface
{
    private readonly ?OpenSSLAsymmetricKey $privateKey;

    private readonly OpenSSLAsymmetricKey $publicKey;

    public function __construct(
        OpenSSLAsymmetricKey|string $key,
        private readonly ?string $kid = null,
        private readonly ?Algorithm $algorithm = null,
    ) {
        if ($algorithm !== null && !$algorithm->isRsa()) {
            throw new UnsupportedAlgorithmException(sprintf('Algorithm %s is not an RSA algorithm', $algorithm->value));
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

        KeyPem::assertType($this->publicKey, OPENSSL_KEYTYPE_RSA, 'RSA');

        if ($this->privateKey !== null) {
            KeyPem::assertType($this->privateKey, OPENSSL_KEYTYPE_RSA, 'RSA');
        }
    }

    public static function fromPem(OpenSSLAsymmetricKey|string $key, ?string $kid = null, ?Algorithm $algorithm = null): self
    {
        return new self($key, $kid, $algorithm);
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
        return 'RSA';
    }

    public function supportsAlgorithm(Algorithm $algorithm): bool
    {
        if ($this->algorithm !== null && $this->algorithm !== $algorithm) {
            return false;
        }

        return $algorithm->isRsa();
    }

    public function privateKey(): ?OpenSSLAsymmetricKey
    {
        return $this->privateKey;
    }

    public function publicKey(): OpenSSLAsymmetricKey
    {
        return $this->publicKey;
    }
}
