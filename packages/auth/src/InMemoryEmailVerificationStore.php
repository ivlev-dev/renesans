<?php

declare(strict_types=1);

namespace Renesans\Auth;

final class InMemoryEmailVerificationStore implements EmailVerificationStoreInterface
{
    /**
     * @var array<string, EmailVerificationToken>
     */
    private array $tokens = [];

    public function save(EmailVerificationToken $token): void
    {
        foreach ($this->tokens as $hash => $existing) {
            if ($existing->userId === $token->userId) {
                unset($this->tokens[$hash]);
            }
        }

        $this->tokens[$token->tokenHash] = $token;
    }

    public function findByTokenHash(string $tokenHash): ?EmailVerificationToken
    {
        return $this->tokens[$tokenHash] ?? null;
    }

    public function consume(string $tokenHash, int $now): ?EmailVerificationToken
    {
        $token = $this->tokens[$tokenHash] ?? null;

        if ($token === null) {
            return null;
        }

        unset($this->tokens[$tokenHash]);

        if ($token->isExpired($now)) {
            return null;
        }

        return $token;
    }

    public function deleteByTokenHash(string $tokenHash): bool
    {
        if (!isset($this->tokens[$tokenHash])) {
            return false;
        }

        unset($this->tokens[$tokenHash]);

        return true;
    }

    public function deleteForUser(string $userId): void
    {
        foreach ($this->tokens as $hash => $token) {
            if ($token->userId === $userId) {
                unset($this->tokens[$hash]);
            }
        }
    }

    public function gc(int $now): int
    {
        $removed = 0;

        foreach ($this->tokens as $hash => $token) {
            if ($token->isExpired($now)) {
                unset($this->tokens[$hash]);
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
     * @return list<EmailVerificationToken>
     */
    public function all(): array
    {
        return array_values($this->tokens);
    }
}
