<?php

declare(strict_types=1);

namespace Renesans\Auth;

final class InMemoryApiTokenStore implements ApiTokenStoreInterface
{
    /**
     * @var array<string, ApiToken>
     */
    private array $tokens = [];

    public function save(ApiToken $token): void
    {
        $this->tokens[$token->id] = $token;
    }

    public function findBySelector(string $selector): ?ApiToken
    {
        return $this->tokens[$selector] ?? null;
    }

    public function findById(string $id): ?ApiToken
    {
        return $this->tokens[$id] ?? null;
    }

    public function listForUser(string $userId): array
    {
        $result = [];

        foreach ($this->tokens as $token) {
            if ($token->userId === $userId) {
                $result[] = $token;
            }
        }

        return $result;
    }

    public function revoke(string $id, int $revokedAt): ?ApiToken
    {
        $token = $this->tokens[$id] ?? null;

        if ($token === null) {
            return null;
        }

        $revoked = $token->withRevokedAt($revokedAt);
        $this->tokens[$id] = $revoked;

        return $revoked;
    }

    public function revokeAllForUser(string $userId, int $revokedAt): int
    {
        $count = 0;

        foreach ($this->tokens as $id => $token) {
            if ($token->userId !== $userId || $token->isRevoked()) {
                continue;
            }

            $this->tokens[$id] = $token->withRevokedAt($revokedAt);
            $count++;
        }

        return $count;
    }

    public function touchLastUsed(string $id, int $lastUsedAt): void
    {
        $token = $this->tokens[$id] ?? null;

        if ($token === null) {
            return;
        }

        $this->tokens[$id] = $token->withLastUsedAt($lastUsedAt);
    }

    public function gc(int $now): int
    {
        $removed = 0;

        foreach ($this->tokens as $id => $token) {
            if ($token->isExpired($now)) {
                unset($this->tokens[$id]);
                $removed++;
            }
        }

        return $removed;
    }

    public function count(): int
    {
        return count($this->tokens);
    }

    /**
     * @return list<ApiToken>
     */
    public function all(): array
    {
        return array_values($this->tokens);
    }
}
