<?php

declare(strict_types=1);

namespace Renesans\EventLoop\Internal;

final class TimerQueue
{
    /** @var \SplMinHeap<int> */
    private \SplMinHeap $heap;

    /** @var array<int, int|array<int, true>> */
    private array $buckets = [];

    private int $bucketEntries = 0;

    /** @var array<int, int> */
    private array $periods = [];

    /** @var array<int, \Closure> */
    private array $callbacks = [];

    /** @var array<int, array<int, mixed>> */
    private array $args = [];

    /** @var list<int> */
    private array $readyOrder = [];

    private int $readyHead = 0;

    /** @var array<int, int> */
    private array $readyExpire = [];

    private int $nextId = 0;

    public function __construct()
    {
        $this->heap = new \SplMinHeap();
    }

    /**
     * @param array<int, mixed> $args
     */
    public function schedule(int $now, int $delayNs, callable $callback, array $args = [], int $intervalNs = 0): int
    {
        if ($delayNs < 0) {
            throw new \InvalidArgumentException('Delay must not be negative');
        }

        if ($intervalNs < 0) {
            throw new \InvalidArgumentException('Interval must not be negative');
        }

        $id = ++$this->nextId;
        $this->callbacks[$id] = $callback instanceof \Closure ? $callback : \Closure::fromCallable($callback);

        if ($intervalNs > 0) {
            $this->periods[$id] = $intervalNs;
        }

        if ($args !== []) {
            $this->args[$id] = $args;
        }

        $this->addToBucket($now + $delayNs, $id);

        return $id;
    }

    public function cancel(int $id): bool
    {
        $active = isset($this->callbacks[$id]);
        $pending = isset($this->readyExpire[$id]);

        if (!$active && !$pending) {
            return false;
        }

        unset($this->callbacks[$id], $this->args[$id], $this->periods[$id], $this->readyExpire[$id]);

        if ($this->bucketEntries > \count($this->callbacks) * 2 + 64) {
            $this->compactHeap();
        }

        return true;
    }

    public function isActive(int $id): bool
    {
        return isset($this->callbacks[$id]);
    }

    public function isEmpty(): bool
    {
        return $this->callbacks === [];
    }

    public function count(): int
    {
        return \count($this->callbacks);
    }

    public function nextExpiration(): ?int
    {
        $ready = $this->nextReadyExpiration();
        $scheduled = $this->peekTopExpire();

        if ($ready === null) {
            return $scheduled;
        }

        if ($scheduled === null) {
            return $ready;
        }

        return \min($ready, $scheduled);
    }

    /**
     * @return list<TimerEntry>
     */
    public function drainDue(int $now): array
    {
        $this->collectDue($now);
        $ready = [];

        while (($entry = $this->takeNextDue()) !== null) {
            $ready[] = $entry;
        }

        return $ready;
    }

    /**
     * @return array{0: list<\Closure>, 1: list<array<int, mixed>>}
     */
    public function drainDueBatches(int $now): array
    {
        $this->collectDue($now);
        $callbacks = [];
        $argsList = [];

        while (($entry = $this->takeNextDueCallback()) !== null) {
            $callbacks[] = $entry[0];
            $argsList[] = $entry[1];
        }

        return [$callbacks, $argsList];
    }

    public function collectDue(int $now): void
    {
        if ($this->readyHead > 0) {
            $count = \count($this->readyOrder);

            if ($this->readyHead >= $count) {
                $this->readyOrder = [];
                $this->readyHead = 0;
            } elseif ($this->readyHead >= 1024 && $this->readyHead * 2 >= $count) {
                $this->readyOrder = \array_slice($this->readyOrder, $this->readyHead);
                $this->readyHead = 0;
            }
        }

        $heap = $this->heap;

        while (true) {
            $expire = $this->peekTopExpire();

            if ($expire === null || $expire > $now) {
                break;
            }

            $heap->extract();
            $bucket = $this->buckets[$expire] ?? null;
            unset($this->buckets[$expire]);

            if ($bucket === null) {
                continue;
            }

            if (\is_int($bucket)) {
                $this->bucketEntries--;

                if (isset($this->callbacks[$bucket])) {
                    $this->enqueueReady($bucket, $expire, $now);
                }

                continue;
            }

            $this->bucketEntries -= \count($bucket);
            $ids = [];

            foreach ($bucket as $id => $_) {
                if (isset($this->callbacks[$id])) {
                    $ids[] = $id;
                }
            }

            if (\count($ids) > 1) {
                \sort($ids, \SORT_NUMERIC);
            }

            foreach ($ids as $id) {
                $this->enqueueReady($id, $expire, $now);
            }
        }

        if ($this->bucketEntries > \count($this->callbacks) * 2 + 64) {
            $this->compactHeap();
        }
    }

    /**
     * @return array{0: \Closure, 1: array<int, mixed>}|null
     */
    public function takeNextDueCallback(): ?array
    {
        $count = \count($this->readyOrder);

        while ($this->readyHead < $count) {
            $id = $this->readyOrder[$this->readyHead++];

            if (!isset($this->readyExpire[$id])) {
                continue;
            }

            unset($this->readyExpire[$id]);

            if (!isset($this->callbacks[$id])) {
                continue;
            }

            $callback = $this->callbacks[$id];
            $arguments = $this->args[$id] ?? [];
            $period = $this->periods[$id] ?? 0;

            if ($period === 0) {
                unset($this->callbacks[$id], $this->args[$id], $this->periods[$id]);
            }

            return [$callback, $arguments];
        }

        $this->readyOrder = [];
        $this->readyHead = 0;

        if ($this->bucketEntries > \count($this->callbacks) * 2 + 64) {
            $this->compactHeap();
        }

        return null;
    }

    public function takeNextDue(): ?TimerEntry
    {
        $count = \count($this->readyOrder);

        while ($this->readyHead < $count) {
            $id = $this->readyOrder[$this->readyHead++];

            if (!isset($this->readyExpire[$id])) {
                continue;
            }

            $expire = $this->readyExpire[$id];
            unset($this->readyExpire[$id]);

            if (!isset($this->callbacks[$id])) {
                continue;
            }

            $callback = $this->callbacks[$id];
            $arguments = $this->args[$id] ?? [];
            $period = $this->periods[$id] ?? 0;
            $periodic = $period > 0;

            if (!$periodic) {
                unset($this->callbacks[$id], $this->args[$id], $this->periods[$id]);
            }

            return new TimerEntry(
                $id,
                $expire,
                $periodic,
                $period,
                $callback,
                $arguments,
                $periodic,
            );
        }

        $this->readyOrder = [];
        $this->readyHead = 0;

        if ($this->bucketEntries > \count($this->callbacks) * 2 + 64) {
            $this->compactHeap();
        }

        return null;
    }

    private function enqueueReady(int $id, int $expire, int $now): void
    {
        $period = $this->periods[$id] ?? 0;

        if ($period > 0) {
            $next = $expire + $period;
            $floor = $now + $period;

            if ($next < $floor) {
                $next = $floor;
            }

            $this->addToBucket($next, $id);
        }

        $this->readyOrder[] = $id;
        $this->readyExpire[$id] = $expire;
    }

    private function nextReadyExpiration(): ?int
    {
        $count = \count($this->readyOrder);

        for ($i = $this->readyHead; $i < $count; $i++) {
            $id = $this->readyOrder[$i];

            if (!isset($this->readyExpire[$id]) || !isset($this->callbacks[$id])) {
                continue;
            }

            return $this->readyExpire[$id];
        }

        return null;
    }

    private function addToBucket(int $expire, int $id): void
    {
        $bucket = $this->buckets[$expire] ?? null;

        if ($bucket === null) {
            $this->buckets[$expire] = $id;
            $this->bucketEntries++;
            $this->heap->insert($expire);

            return;
        }

        if (\is_int($bucket)) {
            $this->buckets[$expire] = [$bucket => true, $id => true];
            $this->bucketEntries++;

            return;
        }

        $bucket[$id] = true;
        $this->buckets[$expire] = $bucket;
        $this->bucketEntries++;
    }

    private function peekTopExpire(): ?int
    {
        $heap = $this->heap;
        $callbacks = $this->callbacks;

        while (!$heap->isEmpty()) {
            $expire = $heap->top();
            $bucket = $this->buckets[$expire] ?? null;

            if ($bucket === null) {
                $heap->extract();

                continue;
            }

            if (\is_int($bucket)) {
                if (isset($callbacks[$bucket])) {
                    return $expire;
                }

                $heap->extract();
                unset($this->buckets[$expire]);
                $this->bucketEntries--;

                continue;
            }

            $hasActive = false;

            foreach ($bucket as $id => $_) {
                if (isset($callbacks[$id])) {
                    $hasActive = true;

                    break;
                }
            }

            if ($hasActive) {
                return $expire;
            }

            $heap->extract();
            unset($this->buckets[$expire]);
            $this->bucketEntries -= \count($bucket);
        }

        return null;
    }

    private function compactHeap(): void
    {
        if ($this->callbacks === []) {
            $this->heap = new \SplMinHeap();
            $this->buckets = [];
            $this->bucketEntries = 0;

            return;
        }

        $callbacks = $this->callbacks;
        $buckets = [];
        $entries = 0;
        $compact = new \SplMinHeap();

        foreach ($this->buckets as $expire => $bucket) {
            if (\is_int($bucket)) {
                if (!isset($callbacks[$bucket])) {
                    continue;
                }

                $buckets[$expire] = $bucket;
                $entries++;
                $compact->insert($expire);

                continue;
            }

            $active = [];

            foreach ($bucket as $id => $_) {
                if (isset($callbacks[$id])) {
                    $active[$id] = true;
                }
            }

            $activeCount = \count($active);

            if ($activeCount === 0) {
                continue;
            }

            if ($activeCount === 1) {
                $buckets[$expire] = \array_key_first($active);
            } else {
                $buckets[$expire] = $active;
            }

            $entries += $activeCount;
            $compact->insert($expire);
        }

        $this->heap = $compact;
        $this->buckets = $buckets;
        $this->bucketEntries = $entries;
    }
}
