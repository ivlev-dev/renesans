<?php

declare(strict_types=1);

namespace Renesans\Session;

/**
 * Optional store capability that lets SessionManager reuse the request
 * timestamp instead of querying the clock a second time during write/touch.
 */
interface SessionStoreClockInterface
{
    /**
     * @param array<string, mixed> $data
     */
    public function writeAt(string $id, array $data, int $ttlSeconds, int $now): void;

    public function touchAt(string $id, int $ttlSeconds, ?int $lastActivityAt, int $now): bool;
}
