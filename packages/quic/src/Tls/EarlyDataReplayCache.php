<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls;

/**
 * Atomic anti-replay store for 0-RTT early-data ticket consumption.
 *
 * Implementations MUST atomically claim a ticket so that concurrent
 * connections (including across server replicas sharing a backend) cannot
 * both accept early data for the same ticket. A claim must remain effective
 * at least until the ticket expiry timestamp.
 */
interface EarlyDataReplayCache
{
    /**
     * Atomically claims the ticket for a single 0-RTT acceptance.
     *
     * @param string $ticket    Session ticket bytes (may be sensitive; implementations should hash it before storing).
     * @param int    $expiresAt Unix timestamp after which the ticket is no longer valid.
     *
     * @return bool true if this call won the claim, false if the ticket was already claimed or is expired.
     */
    public function claim(string $ticket, int $expiresAt): bool;
}
