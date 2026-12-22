<?php

declare(strict_types=1);

namespace Renesans\Database\Postgres\Internal;

use Renesans\Coroutine\Coroutine;
use Renesans\Coroutine\Exception\OperationCancelledException;
use Renesans\Database\Exception\ConnectionException;
use Renesans\EventLoop\StreamWatcher;
use Renesans\EventLoop\Timer;

final class Io
{
    public static function await(bool $readable, mixed $stream, ?int $deadline, string $message): void
    {
        $coroutine = Coroutine::requireCurrent();
        $remaining = $deadline === null ? null : $deadline - \hrtime(true);

        if ($remaining !== null && $remaining <= 0) {
            throw new ConnectionException($message);
        }

        $loop = $coroutine->getLoop();
        $state = new class () {
            public bool $active = true;
            public ?StreamWatcher $watcher = null;
            public ?Timer $timer = null;
        };
        $callback = static function (mixed $stream, StreamWatcher $streamWatcher) use (
            $state,
            $coroutine,
        ): void {
            if (!$state->active) {
                return;
            }

            $state->active = false;
            $state->timer?->cancel();

            $streamWatcher->cancel();
            $coroutine->resume(null);
        };
        $state->watcher = $readable
            ? $loop->onReadable($stream, $callback, true)
            : $loop->onWritable($stream, $callback, true);

        if ($remaining !== null) {
            $state->timer = $loop->delay(
                $remaining / 1_000_000_000,
                static function () use ($state, $coroutine, $message): void {
                    if (!$state->active) {
                        return;
                    }

                    $state->active = false;
                    $state->watcher?->cancel();

                    $coroutine->resumeWithError(new ConnectionException($message));
                },
            );
        }

        $onCancel = static function () use ($state): void {
            if (!$state->active) {
                return;
            }

            $state->active = false;
            $state->watcher?->cancel();
            $state->timer?->cancel();
        };

        try {
            Coroutine::suspend($onCancel);
        } catch (OperationCancelledException) {
            throw new ConnectionException($message);
        } finally {
            if ($state->active) {
                $state->active = false;
                $state->watcher?->cancel();
                $state->timer?->cancel();
            }
        }
    }
}
