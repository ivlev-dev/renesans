<?php

declare(strict_types=1);

namespace Renesans\Encryption;

final class KeyRingMigrator
{
    public function __construct(
        private readonly KeyRing $current,
        private readonly KeyRing $legacy,
    ) {
    }

    /**
     * @param array<string, string> $secrets
     */
    public static function fromSecrets(array $secrets, string $currentKid, string $salt = ''): self
    {
        return new self(
            KeyRing::fromSecrets($secrets, $currentKid, $salt),
            KeyRing::fromLegacySecrets($secrets, $currentKid, $salt),
        );
    }

    public function current(): KeyRing
    {
        return $this->current;
    }

    public function legacy(): KeyRing
    {
        return $this->legacy;
    }

    public function decrypt(string $payload, string $aad = ''): string
    {
        return $this->decryptPayload(EncryptedPayload::fromString($payload), $aad);
    }

    public function decryptPayload(EncryptedPayload $payload, string $aad = ''): string
    {
        try {
            return $this->current->decryptPayload($payload, $aad);
        } catch (EncryptionException $currentError) {
            try {
                return $this->legacy->decryptPayload($payload, $aad);
            } catch (EncryptionException) {
                throw $currentError;
            }
        }
    }

    public function reencrypt(string $payload, string $aad = ''): string
    {
        return $this->current->encrypt($this->decrypt($payload, $aad), $aad);
    }

    public function reencryptPayload(EncryptedPayload $payload, string $aad = ''): EncryptedPayload
    {
        return $this->current->encryptPayload($this->decryptPayload($payload, $aad), $aad);
    }
}
