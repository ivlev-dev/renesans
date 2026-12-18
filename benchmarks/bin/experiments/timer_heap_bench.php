<?php

declare(strict_types=1);

final class TupleTimerHeap
{
    /** @var SplMinHeap<array{int, int}> */
    private SplMinHeap $heap;

    /** @var array<int, int> */
    private array $interval = [];

    /** @var array<int, Closure> */
    private array $callbacks = [];

    /** @var array<int, array<int, mixed>> */
    private array $args = [];

    private int $nextId = 0;

    public function __construct()
    {
        $this->heap = new SplMinHeap();
    }

    public function schedule(int $expire, callable $callback): int
    {
        $id = ++$this->nextId;
        $this->interval[$id] = 1;
        $this->callbacks[$id] = $callback instanceof Closure ? $callback : Closure::fromCallable($callback);
        $this->args[$id] = [];
        $this->heap->insert([$expire, $id]);

        return $id;
    }

    public function cancel(int $id): void
    {
        unset($this->interval[$id], $this->callbacks[$id], $this->args[$id]);
    }

    /**
     * @return list<int>
     */
    public function drain(int $now): array
    {
        $ready = [];
        $heap = $this->heap;
        $interval = &$this->interval;

        while (!$heap->isEmpty()) {
            $root = $heap->top();

            if (!isset($interval[$root[1]])) {
                $heap->extract();
                continue;
            }

            if ($root[0] > $now) {
                break;
            }

            $id = $heap->extract()[1];
            unset($this->interval[$id], $this->callbacks[$id], $this->args[$id]);
            $ready[] = $id;
        }

        return $ready;
    }
}

final class StringTimerHeap
{
    /** @var SplMinHeap<string> */
    private SplMinHeap $heap;

    /** @var array<int, int> */
    private array $interval = [];

    /** @var array<int, Closure> */
    private array $callbacks = [];

    /** @var array<int, array<int, mixed>> */
    private array $args = [];

    private int $nextId = 0;

    public function __construct()
    {
        $this->heap = new SplMinHeap();
    }

    public function schedule(int $expire, callable $callback): int
    {
        $id = ++$this->nextId;
        $this->interval[$id] = 1;
        $this->callbacks[$id] = $callback instanceof Closure ? $callback : Closure::fromCallable($callback);
        $this->args[$id] = [];
        $this->heap->insert(sprintf('%020d:%020d', $expire, $id));

        return $id;
    }

    public function cancel(int $id): void
    {
        unset($this->interval[$id], $this->callbacks[$id], $this->args[$id]);
    }

    /**
     * @return list<int>
     */
    public function drain(int $now): array
    {
        $ready = [];
        $heap = $this->heap;
        $interval = &$this->interval;

        while (!$heap->isEmpty()) {
            $root = $heap->top();
            $expire = (int) substr($root, 0, 20);
            $id = (int) substr($root, 21);

            if (!isset($interval[$id])) {
                $heap->extract();
                continue;
            }

            if ($expire > $now) {
                break;
            }

            $heap->extract();
            unset($this->interval[$id], $this->callbacks[$id], $this->args[$id]);
            $ready[] = $id;
        }

        return $ready;
    }
}

final class BucketTimerHeap
{
    /** @var SplMinHeap<int> */
    private SplMinHeap $heap;

    /** @var array<int, array<int, true>> */
    private array $buckets = [];

    /** @var array<int, int> */
    private array $interval = [];

    /** @var array<int, Closure> */
    private array $callbacks = [];

    /** @var array<int, array<int, mixed>> */
    private array $args = [];

    private int $nextId = 0;

    public function __construct()
    {
        $this->heap = new SplMinHeap();
    }

    public function schedule(int $expire, callable $callback): int
    {
        $id = ++$this->nextId;
        $this->interval[$id] = 1;
        $this->callbacks[$id] = $callback instanceof Closure ? $callback : Closure::fromCallable($callback);
        $this->args[$id] = [];

        if (!isset($this->buckets[$expire])) {
            $this->buckets[$expire] = [];
            $this->heap->insert($expire);
        }

        $this->buckets[$expire][$id] = true;

        return $id;
    }

    public function cancel(int $id): void
    {
        unset($this->interval[$id], $this->callbacks[$id], $this->args[$id]);
    }

    /**
     * @return list<int>
     */
    public function drain(int $now): array
    {
        $ready = [];
        $heap = $this->heap;
        $buckets = &$this->buckets;
        $interval = &$this->interval;

        while (!$heap->isEmpty()) {
            $expire = $heap->top();

            if ($expire > $now) {
                break;
            }

            $heap->extract();
            $bucket = $buckets[$expire] ?? [];
            unset($buckets[$expire]);
            $ids = [];

            foreach ($bucket as $id => $_) {
                if (isset($interval[$id])) {
                    $ids[] = $id;
                }
            }

            if ($ids === []) {
                continue;
            }

            sort($ids, SORT_NUMERIC);

            foreach ($ids as $id) {
                unset($interval[$id], $this->callbacks[$id], $this->args[$id]);
                $ready[] = $id;
            }
        }

        return $ready;
    }
}

final class CompactBucketTimerHeap
{
    /** @var SplMinHeap<int> */
    private SplMinHeap $heap;

    /** @var array<int, int|array<int, true>> */
    private array $buckets = [];

    /** @var array<int, int> */
    private array $interval = [];

    /** @var array<int, Closure> */
    private array $callbacks = [];

    /** @var array<int, array<int, mixed>> */
    private array $args = [];

    private int $nextId = 0;

    public function __construct()
    {
        $this->heap = new SplMinHeap();
    }

    public function schedule(int $expire, callable $callback): int
    {
        $id = ++$this->nextId;
        $this->interval[$id] = 1;
        $this->callbacks[$id] = $callback instanceof Closure ? $callback : Closure::fromCallable($callback);
        $this->args[$id] = [];
        $existing = $this->buckets[$expire] ?? null;

        if ($existing === null) {
            $this->buckets[$expire] = $id;
            $this->heap->insert($expire);
        } elseif (is_int($existing)) {
            $this->buckets[$expire] = [$existing => true, $id => true];
        } else {
            $this->buckets[$expire][$id] = true;
        }

        return $id;
    }

    public function cancel(int $id): void
    {
        unset($this->interval[$id], $this->callbacks[$id], $this->args[$id]);
    }

    /**
     * @return list<int>
     */
    public function drain(int $now): array
    {
        $ready = [];
        $heap = $this->heap;
        $buckets = &$this->buckets;
        $interval = &$this->interval;

        while (!$heap->isEmpty()) {
            $expire = $heap->top();

            if ($expire > $now) {
                break;
            }

            $heap->extract();
            $bucket = $buckets[$expire] ?? null;
            unset($buckets[$expire]);

            if ($bucket === null) {
                continue;
            }

            $ids = [];

            if (is_int($bucket)) {
                if (isset($interval[$bucket])) {
                    $ids[] = $bucket;
                }
            } else {
                foreach ($bucket as $id => $_) {
                    if (isset($interval[$id])) {
                        $ids[] = $id;
                    }
                }

                sort($ids, SORT_NUMERIC);
            }

            foreach ($ids as $id) {
                unset($interval[$id], $this->callbacks[$id], $this->args[$id]);
                $ready[] = $id;
            }
        }

        return $ready;
    }
}

$case = $argv[1] ?? '';
$n = (int) ($argv[2] ?? 100_000);
$class = match ($case) {
    'tuple' => TupleTimerHeap::class,
    'string' => StringTimerHeap::class,
    'bucket' => BucketTimerHeap::class,
    'compact' => CompactBucketTimerHeap::class,
    default => throw new RuntimeException('Unknown case: ' . $case),
};

$queue = new $class();
$start = hrtime(true);
$before = memory_get_usage(false);
$entries = [];
$maxExpire = 0;
$callback = static function (): void {};

for ($i = 0; $i < $n; $i++) {
    $expire = 1_000_000 + (($i * 2654435761) & 0x7FFFFFFF);
    $entries[] = [$queue->schedule($expire, $callback), $expire];

    if ($expire > $maxExpire) {
        $maxExpire = $expire;
    }
}

$populated = memory_get_usage(false) - $before;
$cancelCount = intdiv($n, 5);

for ($i = 0; $i < $cancelCount; $i++) {
    $queue->cancel($entries[$i][0]);
}

$ready = $queue->drain($maxExpire + 1);
$elapsed = (hrtime(true) - $start) / 1e9;

echo json_encode([
    'case' => $case,
    'n' => $n,
    'ops' => $n * 3,
    'seconds' => round($elapsed, 6),
    'ops_per_sec' => round(($n * 3) / max($elapsed, PHP_FLOAT_EPSILON), 2),
    'mem_populated_delta_bytes' => $populated,
    'peak_bytes' => memory_get_peak_usage(true),
    'ready_after_cancel_before_drain' => count($ready),
], JSON_UNESCAPED_SLASHES) . "\n";
