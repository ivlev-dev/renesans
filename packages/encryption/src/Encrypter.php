<?php

declare(strict_types=1);

namespace Renesans\Encryption;

use SodiumException;

final class Encrypter
{
    private readonly string $keyBytes;

    public function __construct(
        Key $key,
        private readonly string $kid = 'default',
    ) {
        self::assertKid($kid);
        $this->keyBytes = $key->bytes();
    }

    public static function fromSecret(
        string $secret,
        string $kid = 'default',
        string $salt = '',
        KeyDerivation $derivation = KeyDerivation::V2,
    ): self {
        return new self(Key::derive($secret, $salt, $derivation), $kid);
    }

    public function kid(): string
    {
        return $this->kid;
    }

    public function encrypt(string $plaintext, string $aad = ''): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);

        try {
            $combined = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(
                $plaintext,
                $aad,
                $nonce,
                $this->keyBytes,
            );
        } catch (SodiumException $exception) {
            throw new EncryptionException('Encryption failed', 0, $exception);
        }

        $tagLength = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES;

        return 'v' . EncryptedPayload::VERSION
            . ':' . $this->kid
            . ':' . self::encode($nonce)
            . ':' . self::encode(substr($combined, 0, -$tagLength))
            . ':' . self::encode(substr($combined, -$tagLength));
    }

    public function decrypt(string $payload, string $aad = ''): string
    {
        return $this->decryptPayload(EncryptedPayload::fromString($payload), $aad);
    }

    public function encryptPayload(string $plaintext, string $aad = ''): EncryptedPayload
    {
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);

        try {
            $combined = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(
                $plaintext,
                $aad,
                $nonce,
                $this->keyBytes,
            );
        } catch (SodiumException $exception) {
            throw new EncryptionException('Encryption failed', 0, $exception);
        }

        $tagLength = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES;
        $ciphertext = substr($combined, 0, -$tagLength);
        $tag = substr($combined, -$tagLength);

        return new EncryptedPayload($this->kid, $nonce, $ciphertext, $tag);
    }

    public function decryptPayload(EncryptedPayload $payload, string $aad = ''): string
    {
        if ($payload->kid !== $this->kid) {
            throw new KeyNotFoundException('No key found for key id: ' . $payload->kid);
        }

        try {
            $plaintext = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
                $payload->ciphertext . $payload->tag,
                $aad,
                $payload->nonce,
                $this->keyBytes,
            );
        } catch (SodiumException $exception) {
            throw new DecryptionException('Decryption failed', 0, $exception);
        }

        if ($plaintext === false) {
            throw new DecryptionException('Decryption failed');
        }

        return $plaintext;
    }

    private static function assertKid(string $kid): void
    {
        $length = strlen($kid);
        if ($length < 1 || $length > 64 || strspn($kid, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789._-') !== $length) {
            throw new InvalidKeyException('Invalid key id');
        }
    }

    private static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
