<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls;

final class ServerTicketStore
{
    private const int MAX_TICKET_LIFETIME = 604_800;
    private const int MAX_TICKETS = 4096;

    /** @var array<string, array{psk: string, expiresAt: int, issuedAt: int, ageAdd: int, maxEarlyData: int, earlyDataUsed: bool}> */
    private array $tickets = [];

    private readonly EarlyDataReplayCache $replayCache;

    private readonly ?SessionTicketStorage $storage;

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
        ?SessionTicketStorage $storage = null,
    ) {
        $this->clock = $clock;
        $this->storage = $storage;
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
        ?SessionTicketStorage $storage = null,
    ): self {
        return new self($replayCache, $clock, true, $storage);
    }

    /**
     * Whether 0-RTT replay protection uses a backend shared across workers/processes.
     */
    public function usesSharedReplayCache(): bool
    {
        return !$this->replayCache instanceof InMemoryEarlyDataReplayCache;
    }

    public function store(string $ticket, string $psk, int $lifetime, int $maxEarlyData = 0, int $ageAdd = 0): void
    {
        if ($ticket === '' || \strlen($psk) !== 32) {
            throw new \InvalidArgumentException('Invalid session ticket or PSK');
        }

        if ($lifetime < 0 || $lifetime > self::MAX_TICKET_LIFETIME) {
            throw new \InvalidArgumentException('Session ticket lifetime is out of range');
        }

        if ($ageAdd < 0 || $ageAdd > 0xFFFF_FFFF) {
            throw new \InvalidArgumentException('Session ticket age_add is out of range');
        }

        $now = $this->now();
        $this->pruneExpired($now);
        $entry = [
            'psk' => $psk,
            'expiresAt' => $now + $lifetime,
            'issuedAt' => \time(),
            'ageAdd' => $ageAdd,
            'maxEarlyData' => \max(0, $maxEarlyData),
            'earlyDataUsed' => false,
        ];

        if ($this->storage !== null) {
            $this->storage->put($ticket, $entry);

            return;
        }

        if (!isset($this->tickets[$ticket]) && \count($this->tickets) >= self::MAX_TICKETS) {
            $oldest = \array_key_first($this->tickets);
            unset($this->tickets[$oldest]);
        }

        $this->tickets[$ticket] = $entry;
    }

    /**
     * @return array{psk: string, maxEarlyData: int, expiresAt: int, issuedAt: int, ageAdd: int}|null
     */
    public function get(string $ticket): ?array
    {
        $entry = $this->storage !== null ? $this->storage->get($ticket) : ($this->tickets[$ticket] ?? null);

        if ($entry === null) {
            return null;
        }

        $now = $this->now();

        if ($entry['expiresAt'] <= $now) {
            $this->remove($ticket);

            return null;
        }

        return [
            'psk' => $entry['psk'],
            'maxEarlyData' => $entry['maxEarlyData'],
            'expiresAt' => $entry['expiresAt'],
            'issuedAt' => $entry['issuedAt'],
            'ageAdd' => $entry['ageAdd'],
        ];
    }

    public function remove(string $ticket): void
    {
        if ($this->storage !== null) {
            $this->storage->delete($ticket);

            return;
        }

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
        $entry = $this->storage !== null ? $this->storage->get($ticket) : ($this->tickets[$ticket] ?? null);

        if ($entry === null) {
            return false;
        }

        $now = $this->now();

        if ($entry['expiresAt'] <= $now) {
            $this->remove($ticket);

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

        $entry['earlyDataUsed'] = true;

        if ($this->storage !== null) {
            $this->storage->put($ticket, $entry);
        } else {
            $this->tickets[$ticket]['earlyDataUsed'] = true;
        }

        return true;
    }

    private function now(): int
    {
        return $this->clock !== null ? ($this->clock)() : \time();
    }

    private function pruneExpired(int $now): void
    {
        foreach ($this->tickets as $ticket => $entry) {
            if ($entry['expiresAt'] <= $now) {
                unset($this->tickets[$ticket]);
            }
        }
    }
}
