<?php

declare(strict_types=1);

namespace Renesans\WebAuthn;

use InvalidArgumentException;
use Renesans\WebAuthn\Internal\Base64Url;

readonly class Credential
{
    /**
     * @var list<string>
     */
    public array $transports;

    /**
     * @param array<mixed> $transports
     */
    public function __construct(
        public string $credentialId,
        public string $userId,
        public string $publicKeyCose,
        public string $userName = '',
        public string $displayName = '',
        public int $signCount = 0,
        public string $aaguid = '',
        array $transports = [],
        public int $createdAt = 0,
        public int $updatedAt = 0,
        public bool $backupEligible = false,
        public bool $backupState = false,
    ) {
        self::assertCanonicalBase64Url($this->credentialId, 'credentialId');
        self::assertCanonicalBase64Url($this->publicKeyCose, 'publicKeyCose');

        if ($this->userId === '') {
            throw new InvalidArgumentException('Credential userId must not be empty.');
        }

        if ($this->signCount < 0) {
            throw new InvalidArgumentException('Credential signCount must not be negative.');
        }

        if ($this->aaguid !== '' && preg_match('/^[0-9a-f]{32}$/D', $this->aaguid) !== 1) {
            throw new InvalidArgumentException('Credential aaguid must be 32 lowercase hexadecimal characters.');
        }

        foreach ($transports as $transport) {
            if (!is_string($transport) || $transport === '') {
                throw new InvalidArgumentException('Credential transports must be non-empty strings.');
            }
        }

        $this->transports = array_values($transports);

        if ($this->createdAt < 0 || $this->updatedAt < 0) {
            throw new InvalidArgumentException('Credential timestamps must not be negative.');
        }
    }

    public function withSignCount(int $signCount, int $updatedAt): self
    {
        return new self(
            credentialId: $this->credentialId,
            userId: $this->userId,
            publicKeyCose: $this->publicKeyCose,
            userName: $this->userName,
            displayName: $this->displayName,
            signCount: $signCount,
            aaguid: $this->aaguid,
            transports: $this->transports,
            createdAt: $this->createdAt,
            updatedAt: $updatedAt,
            backupEligible: $this->backupEligible,
            backupState: $this->backupState,
        );
    }

    public function updated(int $updatedAt): self
    {
        return $this->withSignCount($this->signCount, $updatedAt);
    }

    private static function assertCanonicalBase64Url(string $value, string $name): void
    {
        if ($value === '') {
            throw new InvalidArgumentException('Credential ' . $name . ' must not be empty.');
        }

        try {
            $canonical = Base64Url::encode(Base64Url::decode($value));
        } catch (InvalidArgumentException $exception) {
            throw new InvalidArgumentException('Credential ' . $name . ' must be valid base64url.', 0, $exception);
        }

        if ($canonical !== $value) {
            throw new InvalidArgumentException('Credential ' . $name . ' must be unpadded canonical base64url.');
        }
    }
}
