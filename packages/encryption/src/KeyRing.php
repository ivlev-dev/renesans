<?php

declare(strict_types=1);

namespace Renesans\Encryption;

final class KeyRing
{
    /** @var array<string, Key> */
    private array $keys = [];

    /** @var array<string, Encrypter> */
    private array $encrypters = [];

    /**
     * @param array<string, Key> $keys
     */
    public function __construct(array $keys, private string $currentKid)
    {
        if ($keys === []) {
            throw new InvalidKeyException('Key ring must contain at least one key');
        }

        foreach ($keys as $kid => $key) {
            self::assertKid($kid);
            $this->keys[$kid] = $key;
        }

        self::assertKid($currentKid);
        if (!isset($this->keys[$currentKid])) {
            throw new KeyNotFoundException('Current key id is not present in the key ring: ' . $currentKid);
        }
    }

    /**
     * @param array<string, string> $secrets
     */
    public static function fromSecrets(
        array $secrets,
        string $currentKid,
        string $salt = '',
        KeyDerivation $derivation = KeyDerivation::V2,
    ): self {
        $keys = [];
        foreach ($secrets as $kid => $secret) {
            self::assertKid($kid);
            $keys[$kid] = Key::derive($secret, $salt . ':' . $kid, $derivation);
        }

        return new self($keys, $currentKid);
    }

    /**
     * @param array<string, string> $secrets
     */
    public static function fromLegacySecrets(array $secrets, string $currentKid, string $salt = ''): self
    {
        return self::fromSecrets($secrets, $currentKid, $salt, KeyDerivation::V1Legacy);
    }

    public function currentKid(): string
    {
        return $this->currentKid;
    }

    public function add(string $kid, Key $key): void
    {
        self::assertKid($kid);
        if (isset($this->keys[$kid])) {
            throw new InvalidKeyException('Key id already exists: ' . $kid);
        }

        $this->keys[$kid] = $key;
    }

    public function remove(string $kid): void
    {
        if (!isset($this->keys[$kid])) {
            throw new KeyNotFoundException('Key not found: ' . $kid);
        }
        if ($kid === $this->currentKid) {
            throw new InvalidKeyException('Cannot remove the current key');
        }

        unset($this->keys[$kid], $this->encrypters[$kid]);
    }

    public function has(string $kid): bool
    {
        return isset($this->keys[$kid]);
    }

    public function key(string $kid): Key
    {
        return $this->keys[$kid] ?? throw new KeyNotFoundException('Key not found: ' . $kid);
    }

    /**
     * @return list<string>
     */
    public function kids(): array
    {
        return array_keys($this->keys);
    }

    public function setCurrent(string $kid): void
    {
        if (!isset($this->keys[$kid])) {
            throw new KeyNotFoundException('Key not found: ' . $kid);
        }

        $this->currentKid = $kid;
    }

    public function rotate(string $newKid, Key $newKey): void
    {
        $this->add($newKid, $newKey);
        $this->setCurrent($newKid);
    }

    public function encrypt(string $plaintext, string $aad = ''): string
    {
        return $this->encrypterFor($this->currentKid)->encrypt($plaintext, $aad);
    }

    public function encryptWithKeyId(string $kid, string $plaintext, string $aad = ''): string
    {
        return $this->encrypterFor($kid)->encrypt($plaintext, $aad);
    }

    public function encryptPayload(string $plaintext, string $aad = ''): EncryptedPayload
    {
        return $this->encrypterFor($this->currentKid)->encryptPayload($plaintext, $aad);
    }

    public function decrypt(string $payload, string $aad = ''): string
    {
        return $this->decryptPayload(EncryptedPayload::fromString($payload), $aad);
    }

    public function decryptPayload(EncryptedPayload $payload, string $aad = ''): string
    {
        return $this->encrypterFor($payload->kid)->decryptPayload($payload, $aad);
    }

    public function reencrypt(string $payload, string $aad = ''): string
    {
        return $this->encrypt($this->decrypt($payload, $aad), $aad);
    }

    public function reencryptPayload(EncryptedPayload $payload, string $aad = ''): EncryptedPayload
    {
        return $this->encryptPayload($this->decryptPayload($payload, $aad), $aad);
    }

    private function encrypterFor(string $kid): Encrypter
    {
        $encrypter = $this->encrypters[$kid] ?? null;
        if ($encrypter !== null) {
            return $encrypter;
        }

        $encrypter = new Encrypter($this->key($kid), $kid);
        $this->encrypters[$kid] = $encrypter;

        return $encrypter;
    }

    private static function assertKid(string $kid): void
    {
        $length = strlen($kid);
        if ($length < 1 || $length > 64 || strspn($kid, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789._-') !== $length) {
            throw new InvalidKeyException('Invalid key id');
        }
    }
}
