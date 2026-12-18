<?php

declare(strict_types=1);

namespace Renesans\Http\Client\Internal;

use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Timer;
use Throwable;

final class TimeoutManager
{
    private int $nextId = 0;

    /** @var array<int, array{at: int, callback: \Closure(): void}> */
    private array $entries = [];

    private ?Timer $timer = null;

    private ?int $timerAt = null;

    public function __construct(
        private readonly EventLoop $loop,
    ) {
    }

    public function add(int $at, \Closure $callback): int
    {
        $id = ++$this->nextId;
        $this->entries[$id] = ['at' => $at, 'callback' => $callback];

        if ($this->timer === null || $this->timerAt === null || $at < $this->timerAt) {
            $this->schedule($at);
        }

        return $id;
    }

    public function remove(int $id): void
    {
        unset($this->entries[$id]);

        if ($this->entries === [] && $this->timer !== null) {
            $this->timer->cancel();
            $this->timer = null;
            $this->timerAt = null;
        }
    }

    public function close(): void
    {
        if ($this->timer !== null) {
            $this->timer->cancel();
            $this->timer = null;
            $this->timerAt = null;
        }

        $this->entries = [];
    }

    private function schedule(int $at): void
    {
        if ($this->timer !== null) {
            $this->timer->cancel();
            $this->timer = null;
        }

        $this->timerAt = $at;
        $remaining = ($at - hrtime(true)) / 1_000_000_000;
        $this->timer = $this->loop->delay($remaining > 0.0 ? $remaining : 0.0, $this->fire(...));
    }

    private function fire(): void
    {
        $this->timer = null;
        $this->timerAt = null;
        $now = hrtime(true);
        $due = [];

        foreach ($this->entries as $id => $entry) {
            if ($entry['at'] <= $now) {
                $due[] = $entry['callback'];
                unset($this->entries[$id]);
            }
        }

        foreach ($due as $callback) {
            try {
                $callback();
            } catch (Throwable $error) {
                $this->loop->queue(static function () use ($error): void {
                    throw $error;
                });
            }
        }

        if ($this->entries !== [] && $this->timer === null) {
            $next = null;

            foreach ($this->entries as $entry) {
                if ($next === null || $entry['at'] < $next) {
                    $next = $entry['at'];
                }
            }

            $this->schedule($next);
        }
    }
}
