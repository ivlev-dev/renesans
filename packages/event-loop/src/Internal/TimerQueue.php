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
        if (!isset($this->callbacks[$id])) {
            return false;
        }

        unset($this->callbacks[$id], $this->args[$id], $this->periods[$id]);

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
        return $this->peekTopExpire();
    }

    /**
     * @return list<TimerEntry>
     */
    public function drainDue(int $now): array
    {
        $meta = [];
        [$callbacks, $argsList] = $this->collectDue($now, $meta);
        $ready = [];
        $items = $meta ?? [];
        $count = \count($callbacks);

        for ($i = 0; $i < $count; $i++) {
            $item = $items[$i];
            $periodic = $item[2];
            $ready[] = new TimerEntry(
                $item[0],
                $item[1],
                $periodic,
                $item[3],
                $callbacks[$i],
                $argsList[$i],
                $periodic,
            );
        }

        return $ready;
    }

    /**
     * @return array{0: list<\Closure>, 1: list<array<int, mixed>>}
     */
    public function drainDueBatches(int $now): array
    {
        $meta = null;

        return $this->collectDue($now, $meta);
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

    /**
     * @param array<int, array{0: int, 1: int, 2: bool, 3: int}>|null $meta
     * @return array{0: list<\Closure>, 1: list<array<int, mixed>>}
     */
    private function collectDue(int $now, ?array &$meta): array
    {
        $heap = $this->heap;
        $callbacks = &$this->callbacks;
        $periods = &$this->periods;
        $args = &$this->args;
        $readyCallbacks = [];
        $readyArgs = [];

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

                if (!isset($callbacks[$bucket])) {
                    continue;
                }

                $id = $bucket;
                $period = $periods[$id] ?? 0;
                $callback = $callbacks[$id];
                $arguments = $args[$id] ?? [];

                if ($period > 0) {
                    $next = $expire + $period;
                    $floor = $now + $period;

                    if ($next < $floor) {
                        $next = $floor;
                    }

                    $this->addToBucket($next, $id);

                    if ($meta !== null) {
                        $meta[] = [$id, $next, true, $period];
                    }
                } else {
                    unset($callbacks[$id], $args[$id], $periods[$id]);

                    if ($meta !== null) {
                        $meta[] = [$id, $expire, false, 0];
                    }
                }

                $readyCallbacks[] = $callback;
                $readyArgs[] = $arguments;

                continue;
            }

            $this->bucketEntries -= \count($bucket);
            $ids = [];

            foreach ($bucket as $id => $_) {
                if (isset($callbacks[$id])) {
                    $ids[] = $id;
                }
            }

            if (\count($ids) > 1) {
                \sort($ids, \SORT_NUMERIC);
            }

            foreach ($ids as $id) {
                $period = $periods[$id] ?? 0;
                $periodic = $period > 0;
                $callback = $callbacks[$id];
                $arguments = $args[$id] ?? [];

                if ($periodic) {
                    $next = $expire + $period;
                    $floor = $now + $period;

                    if ($next < $floor) {
                        $next = $floor;
                    }

                    $this->addToBucket($next, $id);

                    if ($meta !== null) {
                        $meta[] = [$id, $next, true, $period];
                    }
                } else {
                    unset($callbacks[$id], $args[$id], $periods[$id]);

                    if ($meta !== null) {
                        $meta[] = [$id, $expire, false, 0];
                    }
                }

                $readyCallbacks[] = $callback;
                $readyArgs[] = $arguments;
            }
        }

        if ($this->bucketEntries > \count($callbacks) * 2 + 64) {
            $this->compactHeap();
        }

        return [$readyCallbacks, $readyArgs];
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
