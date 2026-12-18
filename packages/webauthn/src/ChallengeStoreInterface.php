<?php

declare(strict_types=1);

namespace Renesans\WebAuthn;

interface ChallengeStoreInterface
{
    public function store(string $challenge, ChallengeData $data, int $ttl): void;

    public function consume(string $challenge, ?int $now = null): ?ChallengeData;

    public function cleanup(?int $now = null): int;
}
