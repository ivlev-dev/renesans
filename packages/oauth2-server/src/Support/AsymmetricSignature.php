<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Support;

use Renesans\Jwt\Algorithm;
use Renesans\Jwt\Exception\SignatureException;
use Renesans\Jwt\Exception\UnsupportedAlgorithmException;
use Renesans\Jwt\Key\DerSignature;
use Renesans\Jwt\Key\EcKey;
use Renesans\Jwt\Key\EdDsaKey;
use Renesans\Jwt\Key\KeyInterface;
use Renesans\Jwt\Key\RsaKey;
use SodiumException;

final class AsymmetricSignature
{
    public static function verify(KeyInterface $key, Algorithm $algorithm, string $input, string $signature): bool
    {
        if ($algorithm->isRsa()) {
            if (!$key instanceof RsaKey) {
                throw new SignatureException('RSA algorithm requires an RSA key');
            }

            $opensslAlgorithm = $algorithm->opensslAlgorithm();

            if ($opensslAlgorithm === null) {
                throw new UnsupportedAlgorithmException(sprintf('Unsupported RSA algorithm: %s', $algorithm->value));
            }

            return openssl_verify($input, $signature, $key->publicKey(), $opensslAlgorithm) === 1;
        }

        if ($algorithm->isEcdsa()) {
            if (!$key instanceof EcKey) {
                throw new SignatureException('ECDSA algorithm requires an EC key');
            }

            $opensslAlgorithm = $algorithm->opensslAlgorithm();
            $partLength = $algorithm->ecdsaPartLength();

            if ($opensslAlgorithm === null || $partLength === null) {
                throw new UnsupportedAlgorithmException(sprintf('Unsupported ECDSA algorithm: %s', $algorithm->value));
            }

            if (strlen($signature) !== $partLength * 2) {
                return false;
            }

            return openssl_verify(
                $input,
                DerSignature::rawToDer($signature, $partLength),
                $key->publicKey(),
                $opensslAlgorithm,
            ) === 1;
        }

        if ($algorithm->isEdDsa()) {
            if (!$key instanceof EdDsaKey) {
                throw new SignatureException('EdDSA algorithm requires an Ed25519 key');
            }

            if (strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
                return false;
            }

            $publicKey = $key->publicKey();

            if ($publicKey === '') {
                return false;
            }

            try {
                return sodium_crypto_sign_verify_detached($signature, $input, $publicKey);
            } catch (SodiumException) {
                return false;
            }
        }

        throw new UnsupportedAlgorithmException(sprintf('Unsupported algorithm: %s', $algorithm->value));
    }
}
