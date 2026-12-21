<?php

declare(strict_types=1);

namespace Renesans\Session;

/**
 * Optional store capability: refresh session TTL and activity metadata without
 * rewriting the serialized session payload.
 *
 * Implementations are responsible for enforcing the refreshed TTL on read().
 */
interface SessionStoreTouchInterface
{
    /**
     * Extend the session TTL and update activity metadata if the session exists.
     *
     * @return bool true when the session exists and was touched, false when it is missing
     */
    public function touch(string $id, int $ttlSeconds, ?int $lastActivityAt = null): bool;
}
