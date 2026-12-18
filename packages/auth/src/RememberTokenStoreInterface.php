<?php

declare(strict_types=1);

namespace Renesans\Auth;

interface RememberTokenStoreInterface
{
    public function find(string $selector): ?RememberToken;

    public function save(RememberToken $token): void;

    public function delete(string $selector): void;

    public function deleteForUser(string $userId): void;

    public function gc(int $now): int;
}
