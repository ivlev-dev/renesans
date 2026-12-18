<?php

declare(strict_types=1);

namespace Renesans\Auth;

interface ApiTokenStoreInterface
{
    public function save(ApiToken $token): void;

    public function findBySelector(string $selector): ?ApiToken;

    public function findById(string $id): ?ApiToken;

    /**
     * @return list<ApiToken>
     */
    public function listForUser(string $userId): array;

    public function revoke(string $id, int $revokedAt): ?ApiToken;

    public function revokeAllForUser(string $userId, int $revokedAt): int;

    public function touchLastUsed(string $id, int $lastUsedAt): void;

    public function gc(int $now): int;
}
