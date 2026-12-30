<?php

declare(strict_types=1);

namespace Renesans\Session;

interface SessionStoreLockInterface
{
    public function acquireLock(string $id, string $token, int $ttlSeconds): bool;

    public function releaseLock(string $id, string $token): void;
}
