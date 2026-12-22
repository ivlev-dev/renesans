<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls;

final class ServerTicketStore
{
    /** @var array<string, array{psk: string, expiresAt: int, maxEarlyData: int, earlyDataUsed: bool}> */
    private array $tickets = [];

    private readonly EarlyDataReplayCache $replayCache;

    /** @var (\Closure(): int)|null */
    private readonly ?\Closure $clock;

    /**
     * @param EarlyDataReplayCache|null $replayCache            shared/distributed anti-replay backend for 0-RTT
     * @param (\Closure(): int)|null    $clock                  optional clock returning unix time (for tests)
     * @param bool                      $requireSharedReplayCache fail fast if only the single-process in-memory cache is used
     */
    public function __construct(
        ?EarlyDataReplayCache $replayCache = null,
        ?\Closure $clock = null,
        bool $requireSharedReplayCache = false,
    ) {
        $this->clock = $clock;
        $cache = $replayCache ?? new InMemoryEarlyDataReplayCache($clock);

        if ($requireSharedReplayCache && $cache instanceof InMemoryEarlyDataReplayCache) {
            throw new \InvalidArgumentException(
                'A shared/distributed 0-RTT replay cache is required for multi-worker deployments; '
                . 'InMemoryEarlyDataReplayCache is single-process only',
            );
        }

        $this->replayCache = $cache;
    }

    /**
     * Creates a fail-closed ticket store for multi-worker/multi-node deployments.
     * Pass a shared backend such as Internal\RedisEarlyDataReplayCache (SET NX PX).
     */
    public static function forMultiWorker(
        EarlyDataReplayCache $replayCache,
        ?\Closure $clock = null,
    ): self {
        return new self($replayCache, $clock, true);
    }

    /**
     * Whether 0-RTT replay protection uses a backend shared across workers/processes.
     */
    public function usesSharedReplayCache(): bool
    {
        return !$this->replayCache instanceof InMemoryEarlyDataReplayCache;
    }

    public function store(string $ticket, string $psk, int $lifetime, int $maxEarlyData = 0): void
    {
        if ($ticket === '' || \strlen($psk) !== 32) {
            throw new \InvalidArgumentException('Invalid session ticket or PSK');
        }

        $this->tickets[$ticket] = [
            'psk' => $psk,
            'expiresAt' => $this->now() + \max(0, $lifetime),
            'maxEarlyData' => \max(0, $maxEarlyData),
            'earlyDataUsed' => false,
        ];
    }

    /**
     * @return array{psk: string, maxEarlyData: int}|null
     */
    public function get(string $ticket): ?array
    {
        $entry = $this->tickets[$ticket] ?? null;

        if ($entry === null) {
            return null;
        }

        if ($entry['expiresAt'] < $this->now()) {
            unset($this->tickets[$ticket]);

            return null;
        }

        return ['psk' => $entry['psk'], 'maxEarlyData' => $entry['maxEarlyData']];
    }

    public function remove(string $ticket): void
    {
        unset($this->tickets[$ticket]);
    }

    /**
     * Atomically consumes the single allowed 0-RTT use of a ticket.
     *
     * 1-RTT PSK resumption remains available after this call; only early data
     * is rejected on replay.
     */
    public function consumeEarlyData(string $ticket): bool
    {
        $entry = $this->tickets[$ticket] ?? null;

        if ($entry === null) {
            return false;
        }

        $now = $this->now();

        if ($entry['expiresAt'] < $now) {
            unset($this->tickets[$ticket]);

            return false;
        }

        if ($entry['maxEarlyData'] <= 0 || $entry['earlyDataUsed']) {
            return false;
        }

        $claimed = $this->replayCache instanceof InMemoryEarlyDataReplayCache
            ? $this->replayCache->claimAt($ticket, $entry['expiresAt'], $now)
            : $this->replayCache->claim($ticket, $entry['expiresAt']);

        if (!$claimed) {
            return false;
        }

        $this->tickets[$ticket]['earlyDataUsed'] = true;

        return true;
    }

    private function now(): int
    {
        return $this->clock !== null ? ($this->clock)() : \time();
    }
}
