<?php

declare(strict_types=1);

namespace Renesans\Auth;

final class InMemoryRememberTokenStore implements RememberTokenStoreInterface
{
    /**
     * @var array<string, RememberToken>
     */
    private array $tokens = [];

    public function find(string $selector): ?RememberToken
    {
        return $this->tokens[$selector] ?? null;
    }

    public function save(RememberToken $token): void
    {
        $this->tokens[$token->getSelector()] = $token;
    }

    public function delete(string $selector): void
    {
        unset($this->tokens[$selector]);
    }

    public function deleteForUser(string $userId): void
    {
        foreach ($this->tokens as $selector => $token) {
            if ($token->getUserId() === $userId) {
                unset($this->tokens[$selector]);
            }
        }
    }

    public function gc(int $now): int
    {
        $removed = 0;

        foreach ($this->tokens as $selector => $token) {
            if ($token->isExpired($now)) {
                unset($this->tokens[$selector]);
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
     * @return list<RememberToken>
     */
    public function all(): array
    {
        return array_values($this->tokens);
    }
}
