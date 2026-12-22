<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls\Internal;

use InvalidArgumentException;
use Renesans\Quic\Tls\EarlyDataReplayCache;

/**
 * 0-RTT replay cache backed by an injected "SET key value NX PX ttl" primitive.
 *
 * The injected callable is expected to implement atomic Redis-like semantics:
 *
 *     callable(string $key, string $value, int $ttlMilliseconds): bool
 *
 * It must set the key only if it does not exist (NX), expire it after the
 * given positive TTL in milliseconds (PX), and return true only when the key
 * was newly created by this call. Returning false means the key already
 * existed (replay) or the operation failed. This allows wiring Redis, ValKey,
 * Memcached-style stores or an in-memory test double without adding a package
 * dependency.
 *
 * Multi-worker/multi-node QUIC servers MUST use a shared replay cache (this
 * adapter or an equivalent shared EarlyDataReplayCache implementation) together
 * with ServerTicketStore::forMultiWorker() or requireSharedReplayCache: true.
 */
final class RedisEarlyDataReplayCache implements EarlyDataReplayCache
{
    /** @var \Closure(string, string, int): bool */
    private readonly \Closure $setNxPx;

    /** @var \Closure(): int */
    private readonly \Closure $clock;

    /**
     * @param callable(string, string, int): bool $setNxPx
     * @param (\Closure(): int)|null              $clock
     */
    public function __construct(
        callable $setNxPx,
        private readonly string $keyPrefix = 'quic:0rtt:',
        ?\Closure $clock = null,
    ) {
        if ($this->keyPrefix === '') {
            throw new InvalidArgumentException('Replay cache key prefix must not be empty');
        }

        $this->setNxPx = \Closure::fromCallable($setNxPx);
        $this->clock = $clock ?? static fn (): int => \time();
    }

    public function claim(string $ticket, int $expiresAt): bool
    {
        if ($ticket === '') {
            throw new InvalidArgumentException('Session ticket must not be empty');
        }

        $now = ($this->clock)();
        $ttlMilliseconds = ($expiresAt - $now) * 1000;

        if ($ttlMilliseconds <= 0) {
            return false;
        }

        $key = $this->keyPrefix . \hash('sha256', $ticket);

        return ($this->setNxPx)($key, '1', $ttlMilliseconds) === true;
    }
}
