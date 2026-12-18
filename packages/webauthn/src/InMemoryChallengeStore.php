<?php

declare(strict_types=1);

namespace Renesans\WebAuthn;

use Closure;

final class InMemoryChallengeStore implements ChallengeStoreInterface
{
    /**
     * @var array<string, ChallengeData>
     */
    private array $entries = [];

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

    public function store(string $challenge, ChallengeData $data, int $ttl): void
    {
        if ($challenge === '') {
            throw new ChallengeException('Challenge must not be empty.');
        }

        if ($ttl < 1) {
            throw new ChallengeException('Challenge TTL must be at least one second.');
        }

        $now = $this->now();
        $expiresAt = $now + $ttl;

        if ($data->challenge === $challenge && $data->createdAt === $now && $data->expiresAt === $expiresAt) {
            $this->entries[$challenge] = $data;

            return;
        }

        $this->entries[$challenge] = new ChallengeData(
            challenge: $challenge,
            type: $data->type,
            rpId: $data->rpId,
            userId: $data->userId,
            allowCredentials: $data->allowCredentials,
            createdAt: $now,
            expiresAt: $expiresAt,
            metadata: $data->metadata,
        );
    }

    public function consume(string $challenge, ?int $now = null): ?ChallengeData
    {
        $data = $this->entries[$challenge] ?? null;

        if ($data === null) {
            return null;
        }

        unset($this->entries[$challenge]);
        $currentTime = $now ?? $this->now();

        if ($currentTime >= $data->expiresAt) {
            return null;
        }

        return $data;
    }

    public function cleanup(?int $now = null): int
    {
        $currentTime = $now ?? $this->now();
        $removed = 0;

        foreach ($this->entries as $challenge => $data) {
            if ($currentTime >= $data->expiresAt) {
                unset($this->entries[$challenge]);
                $removed++;
            }
        }

        return $removed;
    }

    public function count(): int
    {
        return count($this->entries);
    }

    private function now(): int
    {
        return $this->clock === null ? time() : ($this->clock)();
    }
}
