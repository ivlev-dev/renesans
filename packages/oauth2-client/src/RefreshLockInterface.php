<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Client;

interface RefreshLockInterface
{
    public function acquire(string $key, int $timeoutSeconds): bool;

    public function release(string $key): void;
}
