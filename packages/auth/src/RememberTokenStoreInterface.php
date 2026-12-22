<?php

declare(strict_types=1);

namespace Renesans\Auth;

interface RememberTokenStoreInterface
{
    public function find(string $selector): ?RememberToken;

    /**
     * Atomically consumes a token only when the selector exists, is not expired and the validator hash matches.
     * Implementations must record consumed selectors long enough to detect replay and report reuse with the user id.
     */
    public function consume(string $selector, string $validatorHash, int $now): RememberTokenConsumeResult;

    public function save(RememberToken $token): void;

    public function delete(string $selector): void;

    public function deleteForUser(string $userId): void;

    public function gc(int $now): int;
}
