<?php

declare(strict_types=1);

namespace Renesans\Encryption;

final readonly class EncryptedPayload
{
    public const VERSION = '1';

    public const int MAX_ENCODED_LENGTH = 22_369_626;

    public function __construct(
        public string $kid,
        public string $nonce,
        public string $ciphertext,
        public string $tag,
        public string $version = self::VERSION,
    ) {
        if ($version !== self::VERSION) {
            throw new DecryptionException('Unsupported payload version');
        }
        $kidLength = strlen($kid);
        if ($kidLength < 1 || $kidLength > 64 || strspn($kid, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789._-') !== $kidLength) {
            throw new DecryptionException('Invalid key id');
        }
        if (strlen($nonce) !== SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES) {
            throw new DecryptionException('Invalid nonce length');
        }
        if (strlen($tag) !== SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES) {
            throw new DecryptionException('Invalid authentication tag length');
        }
    }

    public function toString(): string
    {
        return 'v' . $this->version
            . ':' . $this->kid
            . ':' . self::encode($this->nonce)
            . ':' . self::encode($this->ciphertext)
            . ':' . self::encode($this->tag);
    }

    public function __toString(): string
    {
        return $this->toString();
    }

    public static function fromString(string $payload): self
    {
        if (strlen($payload) > self::MAX_ENCODED_LENGTH) {
            throw new DecryptionException('Encrypted payload is too large');
        }

        $parts = explode(':', $payload, 5);
        if (count($parts) !== 5) {
            throw new DecryptionException('Invalid payload format');
        }

        [$version, $kid, $nonce, $ciphertext, $tag] = $parts;
        $versionLength = strlen($version);
        if ($versionLength < 2
            || $version[0] !== 'v'
            || strspn($version, '0123456789', 1) !== $versionLength - 1
        ) {
            throw new DecryptionException('Invalid payload version');
        }

        return new self(
            $kid,
            self::decode($nonce, 'nonce'),
            self::decode($ciphertext, 'ciphertext'),
            self::decode($tag, 'tag'),
            substr($version, 1),
        );
    }

    /**
     * @return array{version: string, kid: string, nonce: string, ciphertext: string, tag: string}
     */
    public function toArray(): array
    {
        return [
            'version' => $this->version,
            'kid' => $this->kid,
            'nonce' => self::encode($this->nonce),
            'ciphertext' => self::encode($this->ciphertext),
            'tag' => self::encode($this->tag),
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        foreach (['version', 'kid', 'nonce', 'ciphertext', 'tag'] as $field) {
            if (!isset($data[$field]) || !is_string($data[$field])) {
                throw new DecryptionException('Invalid payload field: ' . $field);
            }
        }

        return new self(
            $data['kid'],
            self::decode($data['nonce'], 'nonce'),
            self::decode($data['ciphertext'], 'ciphertext'),
            self::decode($data['tag'], 'tag'),
            $data['version'],
        );
    }

    private static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private static function decode(string $encoded, string $field): string
    {
        $length = strlen($encoded);
        if (strspn($encoded, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_-') !== $length) {
            throw new DecryptionException('Invalid base64url encoding for ' . $field);
        }

        $padding = (4 - $length % 4) % 4;
        $normalized = strtr($encoded, '-_', '+/');
        if ($padding !== 0) {
            $normalized .= str_repeat('=', $padding);
        }
        $decoded = base64_decode($normalized, true);
        if ($decoded === false) {
            throw new DecryptionException('Invalid base64url encoding for ' . $field);
        }

        return $decoded;
    }
}
