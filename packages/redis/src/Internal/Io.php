<?php

declare(strict_types=1);

namespace Renesans\Redis\Internal;

use Renesans\Coroutine\Coroutine;
use Renesans\Coroutine\Exception\OperationCancelledException;
use Renesans\EventLoop\StreamWatcher;
use Renesans\EventLoop\Timer;
use Renesans\Redis\Exception\ConnectionException;
use Renesans\Redis\Exception\TimeoutException;

final class Io
{
    /**
     * @param resource $stream
     */
    public static function await(bool $readable, mixed $stream, ?int $deadline, string $message): void
    {
        $remaining = null;

        if ($deadline !== null) {
            $remaining = ($deadline - hrtime(true)) / 1_000_000_000;

            if ($remaining <= 0.0) {
                throw new TimeoutException($message);
            }
        }

        $coroutine = Coroutine::requireCurrent();
        $loop = $coroutine->getLoop();
        $state = new class () {
            public bool $active = true;
            public ?Timer $timer = null;
            public ?StreamWatcher $watcher = null;
        };

        if ($remaining !== null) {
            $state->timer = $loop->delay($remaining, static function () use ($state, $coroutine, $message): void {
                if (!$state->active) {
                    return;
                }

                $state->active = false;
                $state->watcher?->cancel();
                $coroutine->resumeWithError(new TimeoutException($message));
            });
        }

        $callback = static function () use ($state, $coroutine): void {
            if (!$state->active) {
                return;
            }

            $state->active = false;
            $state->timer?->cancel();
            $coroutine->resume(null);
        };

        $state->watcher = $readable
            ? $loop->onReadable($stream, $callback, true)
            : $loop->onWritable($stream, $callback, true);

        $onCancel = static function () use ($state): void {
            if (!$state->active) {
                return;
            }

            $state->active = false;
            $state->timer?->cancel();
            $state->watcher?->cancel();
        };

        try {
            Coroutine::suspend($onCancel);
        } catch (OperationCancelledException $error) {
            throw new ConnectionException($message, 0, $error);
        } finally {
            if ($state->active) {
                $state->active = false;
                $state->timer?->cancel();
                $state->watcher?->cancel();
            }

            $state->timer = null;
            $state->watcher = null;
        }
    }
}
