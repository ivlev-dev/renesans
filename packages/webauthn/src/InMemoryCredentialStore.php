<?php

declare(strict_types=1);

namespace Renesans\WebAuthn;

use Closure;
use InvalidArgumentException;

final class InMemoryCredentialStore implements AtomicCredentialStoreInterface
{
    /**
     * @var array<string, Credential>
     */
    private array $credentials = [];

    /**
     * @var array<string, array<string, true>>
     */
    private array $credentialsByUser = [];

    /**
     * @var (Closure(): int)|null
     */
    private readonly ?Closure $clock;

    /**
     * @param (Closure(): int)|null $clock
     */
    public function __construct(?Closure $clock = null)
    {
        $this->clock = $clock;
    }

    public function save(Credential $credential): void
    {
        $credentialId = $credential->credentialId;
        $existing = $this->credentials[$credentialId] ?? null;

        if ($existing !== null && $existing->userId !== $credential->userId) {
            $oldUserId = $existing->userId;
            unset($this->credentialsByUser[$oldUserId][$credentialId]);

            if (($this->credentialsByUser[$oldUserId] ?? []) === []) {
                unset($this->credentialsByUser[$oldUserId]);
            }

            $this->credentials[$credentialId] = $credential;
            $this->rebuildUserIndex($credential->userId);

            return;
        }

        $this->credentials[$credentialId] = $credential;
        $this->credentialsByUser[$credential->userId][$credentialId] = true;
    }

    public function saveIfAbsent(Credential $credential): bool
    {
        if (isset($this->credentials[$credential->credentialId])) {
            return false;
        }

        $this->save($credential);

        return true;
    }

    public function findByCredentialId(string $credentialId): ?Credential
    {
        return $this->credentials[$credentialId] ?? null;
    }

    public function findByUserId(string $userId): array
    {
        $credentialIds = $this->credentialsByUser[$userId] ?? null;

        if ($credentialIds === null) {
            return [];
        }

        $result = [];

        foreach ($credentialIds as $credentialId => $_) {
            $credential = $this->credentials[$credentialId] ?? null;

            if ($credential !== null) {
                $result[] = $credential;
            }
        }

        return $result;
    }

    public function updateSignCount(string $credentialId, int $signCount): void
    {
        if ($signCount < 0) {
            throw new InvalidArgumentException('Sign count must not be negative.');
        }

        $credential = $this->credentials[$credentialId] ?? null;

        if ($credential === null) {
            throw new CredentialNotFoundException('Credential not found.');
        }

        $this->credentials[$credentialId] = $credential->withSignCount($signCount, $this->now());
    }

    public function delete(string $credentialId): void
    {
        $credential = $this->credentials[$credentialId] ?? null;

        if ($credential === null) {
            return;
        }

        unset($this->credentials[$credentialId], $this->credentialsByUser[$credential->userId][$credentialId]);

        if (($this->credentialsByUser[$credential->userId] ?? []) === []) {
            unset($this->credentialsByUser[$credential->userId]);
        }
    }

    private function rebuildUserIndex(string $userId): void
    {
        $index = [];

        foreach ($this->credentials as $credentialId => $credential) {
            if ($credential->userId === $userId) {
                $index[$credentialId] = true;
            }
        }

        unset($this->credentialsByUser[$userId]);

        if ($index !== []) {
            $this->credentialsByUser[$userId] = $index;
        }
    }

    private function now(): int
    {
        return $this->clock === null ? time() : ($this->clock)();
    }
}
