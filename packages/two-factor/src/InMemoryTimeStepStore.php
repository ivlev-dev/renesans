<?php

declare(strict_types=1);

namespace Renesans\TwoFactor;

use Closure;
use InvalidArgumentException;
use SplMinHeap;

final class InMemoryTimeStepStore implements TimeStepStoreInterface
{
    /**
     * @var array<string, int>
     */
    private array $lastUsed = [];

    /**
     * @var array<string, array<int, int>>
     */
    private array $used = [];

    /**
     * @var array<int, array<string, array<int, true>>>
     */
    private array $expiryBuckets = [];

    /**
     * @var SplMinHeap<int>
     */
    private SplMinHeap $expiryHeap;

    private readonly Closure $clock;

    public function __construct(?Closure $clock = null)
    {
        $this->clock = $clock ?? static fn (): int => time();
        $this->expiryHeap = new SplMinHeap();
    }

    public function reserve(string $key, int $step, int $expiresAt): bool
    {
        self::assertKey($key);

        if ($step < 0) {
            throw new InvalidArgumentException('Time step must not be negative.');
        }

        $now = ($this->clock)();

        if ($expiresAt <= $now) {
            return false;
        }

        $this->cleanup($now);

        if (isset($this->lastUsed[$key]) && $step <= $this->lastUsed[$key]) {
            return false;
        }

        if (isset($this->used[$key][$step]) && $this->used[$key][$step] > $now) {
            return false;
        }

        $this->lastUsed[$key] = $step;
        $this->used[$key][$step] = $expiresAt;

        if (!isset($this->expiryBuckets[$expiresAt])) {
            $this->expiryBuckets[$expiresAt] = [];
            $this->expiryHeap->insert($expiresAt);
        }

        $this->expiryBuckets[$expiresAt][$key][$step] = true;

        return true;
    }

    public function cleanup(int $now): int
    {
        $removed = 0;

        while (!$this->expiryHeap->isEmpty()) {
            $expiresAt = $this->expiryHeap->top();

            if ($expiresAt > $now) {
                break;
            }

            $this->expiryHeap->extract();
            $bucket = $this->expiryBuckets[$expiresAt] ?? null;

            if ($bucket === null) {
                continue;
            }

            unset($this->expiryBuckets[$expiresAt]);

            foreach ($bucket as $key => $steps) {
                foreach ($steps as $step => $_) {
                    if (!isset($this->used[$key][$step])) {
                        continue;
                    }

                    unset($this->used[$key][$step]);
                    $removed++;
                }

                if (!isset($this->used[$key]) || $this->used[$key] === []) {
                    unset($this->used[$key]);
                }
            }
        }

        return $removed;
    }

    public function lastUsed(string $key): ?int
    {
        self::assertKey($key);

        return $this->lastUsed[$key] ?? null;
    }

    public function clear(): void
    {
        $this->lastUsed = [];
        $this->used = [];
        $this->expiryBuckets = [];
        $this->expiryHeap = new SplMinHeap();
    }

    private static function assertKey(string $key): void
    {
        if ($key === '' || str_contains($key, "\0")) {
            throw new InvalidArgumentException('Time step key must be a non-empty string without null bytes.');
        }
    }
}
