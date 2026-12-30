<?php

declare(strict_types=1);

namespace Renesans\Jwt\Key;

use OpenSSLAsymmetricKey;
use Renesans\Jwt\Algorithm;
use Renesans\Jwt\Exception\JwtException;
use Renesans\Jwt\Exception\UnsupportedAlgorithmException;

final class EdDsaKey implements KeyInterface
{
    private const OID_ED25519 = "\x2b\x65\x70";

    private readonly ?string $secretKey;

    private readonly string $publicKey;

    public function __construct(
        OpenSSLAsymmetricKey|string $key,
        private readonly ?string $kid = null,
        private readonly ?Algorithm $algorithm = null,
    ) {
        if ($algorithm !== null && !$algorithm->isEdDsa()) {
            throw new UnsupportedAlgorithmException(sprintf('Algorithm %s is not an EdDSA algorithm', $algorithm->value));
        }

        if ($key instanceof OpenSSLAsymmetricKey) {
            $pem = KeyPem::exportPrivate($key);

            if ($pem !== null) {
                [$secret, $public] = self::parsePrivatePem($pem);
            } else {
                $details = KeyPem::details($key);
                $publicPem = $details['key'] ?? null;
                if (!is_string($publicPem)) {
                    throw new JwtException('Unable to extract Ed25519 public key');
                }
                $secret = null;
                $public = self::parsePublicPem($publicPem);
            }

            $this->secretKey = $secret;
            $this->publicKey = $public;

            return;
        }

        if (str_contains($key, '-----BEGIN')) {
            if (str_contains($key, 'PRIVATE KEY')) {
                [$secret, $public] = self::parsePrivatePem($key);
            } else {
                $secret = null;
                $public = self::parsePublicPem($key);
            }

            $this->secretKey = $secret;
            $this->publicKey = $public;

            return;
        }

        $length = strlen($key);

        if ($length === SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            $this->secretKey = $key;
            $this->publicKey = sodium_crypto_sign_publickey_from_secretkey($key);

            return;
        }

        if ($length === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            $this->secretKey = null;
            $this->publicKey = $key;

            return;
        }

        throw new JwtException('Invalid Ed25519 key material');
    }

    public static function fromSeed(string $seed, ?string $kid = null, ?Algorithm $algorithm = null): self
    {
        if (strlen($seed) !== SODIUM_CRYPTO_SIGN_SEEDBYTES) {
            throw new JwtException('Ed25519 seed must be 32 bytes');
        }

        $keyPair = sodium_crypto_sign_seed_keypair($seed);

        return new self(sodium_crypto_sign_secretkey($keyPair), $kid, $algorithm);
    }

    public static function fromKeyPair(string $secretKey, ?string $kid = null, ?Algorithm $algorithm = null): self
    {
        if (strlen($secretKey) === SODIUM_CRYPTO_SIGN_SEEDBYTES) {
            return self::fromSeed($secretKey, $kid, $algorithm);
        }

        if (strlen($secretKey) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            throw new JwtException('Ed25519 secret key must be 32 or 64 bytes');
        }

        return new self($secretKey, $kid, $algorithm);
    }

    public static function fromPublic(string $publicKey, ?string $kid = null, ?Algorithm $algorithm = null): self
    {
        if (strlen($publicKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            throw new JwtException('Ed25519 public key must be 32 bytes');
        }

        return new self($publicKey, $kid, $algorithm);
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
        return 'OKP';
    }

    public function supportsAlgorithm(Algorithm $algorithm): bool
    {
        if ($this->algorithm !== null && $this->algorithm !== $algorithm) {
            return false;
        }

        return $algorithm->isEdDsa();
    }

    public function secretKey(): ?string
    {
        return $this->secretKey;
    }

    public function publicKey(): string
    {
        return $this->publicKey;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private static function parsePrivatePem(string $pem): array
    {
        $der = Asn1::pemToDer($pem);
        $offset = 0;
        $root = Asn1::readTlv($der, $offset);

        if ($root['tag'] !== 0x30 || $offset !== strlen($der)) {
            throw new JwtException('Invalid Ed25519 private key');
        }

        $children = Asn1::children($root['value']);

        if (count($children) < 3 || $children[1]['tag'] !== 0x30 || $children[2]['tag'] !== 0x04) {
            throw new JwtException('Invalid Ed25519 private key structure');
        }

        $algorithmChildren = Asn1::children($children[1]['value']);

        if (
            count($algorithmChildren) !== 1
            || $algorithmChildren[0]['tag'] !== 0x06
            || $algorithmChildren[0]['value'] !== self::OID_ED25519
        ) {
            throw new JwtException('Invalid Ed25519 private key algorithm');
        }

        $octets = $children[2]['value'];

        if (strlen($octets) === SODIUM_CRYPTO_SIGN_SEEDBYTES) {
            $seed = $octets;
        } else {
            $innerOffset = 0;
            $inner = Asn1::readTlv($octets, $innerOffset);

            if ($inner['tag'] !== 0x04 || $innerOffset !== strlen($octets) || strlen($inner['value']) !== SODIUM_CRYPTO_SIGN_SEEDBYTES) {
                throw new JwtException('Invalid Ed25519 private key seed');
            }

            $seed = $inner['value'];
        }

        $keyPair = sodium_crypto_sign_seed_keypair($seed);

        return [sodium_crypto_sign_secretkey($keyPair), sodium_crypto_sign_publickey($keyPair)];
    }

    private static function parsePublicPem(string $pem): string
    {
        $der = Asn1::pemToDer($pem);
        $offset = 0;
        $root = Asn1::readTlv($der, $offset);

        if ($root['tag'] !== 0x30 || $offset !== strlen($der)) {
            throw new JwtException('Invalid Ed25519 public key');
        }

        $children = Asn1::children($root['value']);

        if (count($children) !== 2 || $children[0]['tag'] !== 0x30 || $children[1]['tag'] !== 0x03) {
            throw new JwtException('Invalid Ed25519 public key structure');
        }

        $algorithmChildren = Asn1::children($children[0]['value']);

        if (
            count($algorithmChildren) !== 1
            || $algorithmChildren[0]['tag'] !== 0x06
            || $algorithmChildren[0]['value'] !== self::OID_ED25519
        ) {
            throw new JwtException('Invalid Ed25519 public key algorithm');
        }

        $bitString = $children[1]['value'];

        if (strlen($bitString) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES + 1 || $bitString[0] !== "\x00") {
            throw new JwtException('Invalid Ed25519 public key value');
        }

        return substr($bitString, 1);
    }
}
