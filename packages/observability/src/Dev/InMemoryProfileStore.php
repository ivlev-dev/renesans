<?php

declare(strict_types=1);

namespace Renesans\Observability\Dev;

use Closure;
use InvalidArgumentException;

/**
 * Bounded in-memory LRU store with TTL for request profiles.
 */
final class InMemoryProfileStore implements ProfileStoreInterface
{
    /**
     * @var array<string, array{profile: RequestProfile, expiresAt: float}>
     */
    private array $profiles = [];

    /**
     * @var (Closure(): float)
     */
    private readonly Closure $clock;

    public function __construct(
        private readonly int $maxEntries = 50,
        private readonly float $ttlSeconds = 300.0,
        ?callable $clock = null,
    ) {
        if ($this->maxEntries < 1) {
            throw new InvalidArgumentException('Profile store maxEntries must be at least 1');
        }

        if (!is_finite($this->ttlSeconds) || $this->ttlSeconds <= 0.0) {
            throw new InvalidArgumentException('Profile store ttlSeconds must be a finite positive number');
        }

        $this->clock = $clock === null
            ? static fn (): float => microtime(true)
            : ($clock instanceof Closure ? $clock : Closure::fromCallable($clock));
    }

    public function save(RequestProfile $profile): void
    {
        $now = ($this->clock)();
        $this->purgeExpired($now);

        unset($this->profiles[$profile->token]);
        $this->profiles[$profile->token] = [
            'profile' => $profile,
            'expiresAt' => $now + $this->ttlSeconds,
        ];

        while (count($this->profiles) > $this->maxEntries) {
            unset($this->profiles[array_key_first($this->profiles)]);
        }
    }

    public function get(string $token): ?RequestProfile
    {
        $entry = $this->profiles[$token] ?? null;

        if ($entry === null) {
            return null;
        }

        if ($entry['expiresAt'] <= ($this->clock)()) {
            unset($this->profiles[$token]);

            return null;
        }

        // Move to the most-recently-used position.
        unset($this->profiles[$token]);
        $this->profiles[$token] = $entry;

        return $entry['profile'];
    }

    public function has(string $token): bool
    {
        return $this->get($token) !== null;
    }

    public function count(): int
    {
        $this->purgeExpired(($this->clock)());

        return count($this->profiles);
    }

    public function clear(): void
    {
        $this->profiles = [];
    }

    private function purgeExpired(float $now): void
    {
        foreach ($this->profiles as $token => $entry) {
            if ($entry['expiresAt'] <= $now) {
                unset($this->profiles[$token]);
            }
        }
    }
}
