<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Client;

final class InProcessRefreshLock implements RefreshLockInterface
{
    /**
     * @var array<string, true>
     */
    private static array $locks = [];

    public function acquire(string $key, int $timeoutSeconds): bool
    {
        $deadline = microtime(true) + max(0, $timeoutSeconds);

        do {
            if (!isset(self::$locks[$key])) {
                self::$locks[$key] = true;

                return true;
            }

            if (microtime(true) >= $deadline) {
                return false;
            }

            usleep(1000);
        } while (true);
    }

    public function release(string $key): void
    {
        unset(self::$locks[$key]);
    }
}
