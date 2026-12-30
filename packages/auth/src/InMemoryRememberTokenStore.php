<?php

declare(strict_types=1);

namespace Renesans\Auth;

final class InMemoryRememberTokenStore implements RememberTokenStoreInterface
{
    /**
     * @var array<string, RememberToken>
     */
    private array $tokens = [];

    /**
     * @var array<string, array{userId: string, validatorHash: string, expiresAt: int}>
     */
    private array $consumed = [];

    public function find(string $selector): ?RememberToken
    {
        return $this->tokens[$selector] ?? null;
    }

    public function consume(string $selector, string $validatorHash, int $now): RememberTokenConsumeResult
    {
        if ($selector === '' || str_contains($selector, "\0") || $validatorHash === '') {
            return RememberTokenConsumeResult::rejected();
        }

        $token = $this->tokens[$selector] ?? null;

        if ($token === null) {
            $consumed = $this->consumed[$selector] ?? null;

            if ($consumed !== null) {
                if ($consumed['expiresAt'] <= $now) {
                    unset($this->consumed[$selector]);

                    return RememberTokenConsumeResult::rejected();
                }

                if (!hash_equals($consumed['validatorHash'], $validatorHash)) {
                    return RememberTokenConsumeResult::rejected();
                }

                return RememberTokenConsumeResult::reused($consumed['userId']);
            }

            return RememberTokenConsumeResult::rejected();
        }

        if ($token->isExpired($now)) {
            unset($this->tokens[$selector]);

            return RememberTokenConsumeResult::rejected();
        }

        if (!hash_equals($token->getValidatorHash(), $validatorHash)) {
            return RememberTokenConsumeResult::rejected();
        }

        unset($this->tokens[$selector]);
        $this->consumed[$selector] = [
            'userId' => $token->getUserId(),
            'validatorHash' => $token->getValidatorHash(),
            'expiresAt' => $token->getExpiresAt(),
        ];

        return RememberTokenConsumeResult::consumed($token);
    }

    public function save(RememberToken $token): void
    {
        unset($this->consumed[$token->getSelector()]);
        $this->tokens[$token->getSelector()] = $token;
    }

    public function delete(string $selector): void
    {
        unset($this->tokens[$selector], $this->consumed[$selector]);
    }

    public function deleteForUser(string $userId): void
    {
        foreach ($this->tokens as $selector => $token) {
            if ($token->getUserId() === $userId) {
                unset($this->tokens[$selector]);
            }
        }

        foreach ($this->consumed as $selector => $entry) {
            if ($entry['userId'] === $userId) {
                unset($this->consumed[$selector]);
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

        foreach ($this->consumed as $selector => $entry) {
            if ($entry['expiresAt'] <= $now) {
                unset($this->consumed[$selector]);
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
