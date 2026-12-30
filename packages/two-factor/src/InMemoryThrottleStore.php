<?php

declare(strict_types=1);

namespace Renesans\TwoFactor;

final class InMemoryThrottleStore implements ThrottleStoreInterface
{
    /** @var array<string, array{attempts: int, expiresAt: int}> */
    private array $buckets = [];

    public function hit(string $key, int $decaySeconds, int $now): int
    {
        if ($decaySeconds < 1) {
            $decaySeconds = 1;
        }

        $bucket = $this->buckets[$key] ?? null;

        if ($bucket === null || $bucket['expiresAt'] <= $now) {
            $bucket = ['attempts' => 0, 'expiresAt' => $now + $decaySeconds];
        }

        $bucket['attempts']++;
        $this->buckets[$key] = $bucket;

        if (count($this->buckets) > 1000) {
            foreach ($this->buckets as $bucketKey => $entry) {
                if ($entry['expiresAt'] <= $now) {
                    unset($this->buckets[$bucketKey]);
                }
            }
        }

        return $bucket['attempts'];
    }

    public function clear(string $key): void
    {
        unset($this->buckets[$key]);
    }
}
