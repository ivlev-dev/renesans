<?php

declare(strict_types=1);

namespace Renesans\Coroutine;

use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;

final class TaskGroup
{
    private readonly EventLoop $loop;

    private bool $closed = false;

    private ?\Throwable $failure = null;

    /** @var array<int, array{coroutine: ?Coroutine, done: bool, fulfilled: bool, value: mixed, error: ?\Throwable}> */
    private array $entries = [];

    /** @var array<int, array{0: Coroutine, 1: ?CancellationToken, 2: ?int}> */
    private array $waiters = [];

    private int $nextEntryId = 0;

    private int $nextWaiterId = 0;

    public function __construct(?EventLoop $loop = null)
    {
        $this->loop = $loop ?? (Coroutine::getCurrent()?->getLoop() ?? Loop::get());
    }

    /**
     * @return Future<mixed>
     */
    public function spawn(callable $callback, mixed ...$args): Future
    {
        if ($this->closed) {
            throw new \LogicException('TaskGroup is closed');
        }

        $id = $this->nextEntryId++;
        $coroutine = Coroutine::createOn($this->loop, $callback, ...$args);
        $this->entries[$id] = [
            'coroutine' => $coroutine,
            'done' => false,
            'fulfilled' => false,
            'value' => null,
            'error' => null,
        ];
        $coroutine->onComplete(function (bool $fulfilled, mixed $payload) use ($id): void {
            $this->completeChild($id, $fulfilled, $payload);
        });

        return $coroutine->getFuture();
    }

    /**
     * @return array<int, mixed>
     */
    public function await(?CancellationToken $token = null): array
    {
        $coroutine = Coroutine::requireCurrent();

        if ($token !== null && $token->isCancelled()) {
            $error = $token->getCancellationError();
            $this->cancel($error);

            throw $error;
        }

        if ($this->getPendingCount() === 0) {
            if ($this->failure !== null) {
                throw $this->failure;
            }

            return $this->results();
        }

        $id = ++$this->nextWaiterId;
        $tokenId = null;

        if ($token !== null) {
            $tokenId = $token->addListener(function () use ($id, $token): void {
                $waiter = $this->waiters[$id] ?? null;

                if ($waiter === null) {
                    return;
                }

                unset($this->waiters[$id]);
                $token->removeListener($waiter[2]);
                $error = $token->getCancellationError();
                $this->cancel($error);
                $waiter[0]->resumeWithError($error);
            });
        }

        $this->waiters[$id] = [$coroutine, $token, $tokenId];

        $onCancel = function () use ($id): void {
            $waiter = $this->waiters[$id] ?? null;

            if ($waiter === null) {
                return;
            }

            unset($this->waiters[$id]);

            if ($waiter[1] !== null) {
                $waiter[1]->removeListener($waiter[2]);
            }
        };

        try {
            return Coroutine::suspend($onCancel);
        } finally {
            $waiter = $this->waiters[$id] ?? null;

            if ($waiter !== null) {
                unset($this->waiters[$id]);

                if ($waiter[1] !== null) {
                    $waiter[1]->removeListener($waiter[2]);
                }
            }
        }
    }

    public function cancel(?\Throwable $reason = null): void
    {
        $this->closed = true;
        $firstError = null;
        $ids = \array_keys($this->entries);

        foreach ($ids as $id) {
            $entry = $this->entries[$id] ?? null;

            if ($entry === null || $entry['done'] || $entry['coroutine'] === null || $entry['coroutine']->isTerminated()) {
                continue;
            }

            try {
                $entry['coroutine']->cancel($reason);
            } catch (\Throwable $error) {
                $firstError ??= $error;
            }
        }

        if ($firstError !== null) {
            throw $firstError;
        }
    }

    public function close(): void
    {
        $this->closed = true;
    }

    public function getPendingCount(): int
    {
        $count = 0;

        foreach ($this->entries as $entry) {
            if (!$entry['done']) {
                $count++;
            }
        }

        return $count;
    }

    public function count(): int
    {
        return $this->getPendingCount();
    }

    private function completeChild(int $id, bool $fulfilled, mixed $payload): void
    {
        if (!isset($this->entries[$id]) || $this->entries[$id]['done']) {
            return;
        }

        $this->entries[$id]['done'] = true;
        $this->entries[$id]['fulfilled'] = $fulfilled;
        $this->entries[$id]['coroutine'] = null;

        if ($fulfilled) {
            $this->entries[$id]['value'] = $payload;
        } elseif ($payload instanceof \Throwable) {
            $this->entries[$id]['error'] = $payload;

            if ($this->failure === null) {
                $this->failure = $payload;
                $this->closed = true;
                $this->cancelActiveChildren();
            }
        }

        $this->notifyWaitersIfDone();
    }

    private function cancelActiveChildren(): void
    {
        $ids = \array_keys($this->entries);

        foreach ($ids as $id) {
            $entry = $this->entries[$id] ?? null;

            if ($entry === null || $entry['done'] || $entry['coroutine'] === null || $entry['coroutine']->isTerminated()) {
                continue;
            }

            try {
                $entry['coroutine']->cancel();
            } catch (\Throwable) {
                // Отмена дочерней корутины не должна прерывать остановку группы.
            }
        }
    }

    private function notifyWaitersIfDone(): void
    {
        if ($this->getPendingCount() > 0 || $this->waiters === []) {
            return;
        }

        $waiters = $this->waiters;
        $this->waiters = [];
        $failure = $this->failure;
        $results = $failure === null ? $this->results() : null;

        foreach ($waiters as $waiter) {
            if ($waiter[1] !== null) {
                $waiter[1]->removeListener($waiter[2]);
            }

            if ($failure !== null) {
                $waiter[0]->resumeWithError($failure);
            } else {
                $waiter[0]->resume($results);
            }
        }
    }

    /**
     * @return array<int, mixed>
     */
    private function results(): array
    {
        $results = [];

        foreach ($this->entries as $entry) {
            $results[] = $entry['value'];
        }

        return $results;
    }
}
