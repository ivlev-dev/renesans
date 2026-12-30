<?php

declare(strict_types=1);

namespace Renesans\WebSocket\Internal;

use Renesans\Coroutine\CancellationSource;
use Renesans\Coroutine\Coroutine;
use Renesans\Coroutine\Exception\OperationCancelledException;
use Renesans\EventLoop\Loop;
use Renesans\WebSocket\Exception\TimeoutException;

use function Renesans\Coroutine\awaitReadable;
use function Renesans\Coroutine\awaitWritable;

/**
 * @internal
 */
final class Io
{
    /**
     * @param resource $stream
     * @throws TimeoutException
     */
    public static function await(bool $readable, mixed $stream, ?float $timeout, string $message = 'I/O timed out'): void
    {
        if ($timeout === null) {
            if ($readable) {
                awaitReadable($stream);
            } else {
                awaitWritable($stream);
            }

            return;
        }

        if (!\is_finite($timeout)) {
            throw new \InvalidArgumentException('Timeout must be finite');
        }

        if ($timeout <= 0.0) {
            throw new TimeoutException($message);
        }

        $source = new CancellationSource();
        $loop = Coroutine::getCurrent()?->getLoop() ?? Loop::get();
        $timer = $loop->delay($timeout, static function () use ($source, $message): void {
            if (!$source->isCancelled()) {
                $source->cancel(new TimeoutException($message));
            }
        });

        try {
            if ($readable) {
                awaitReadable($stream, $source->getToken());
            } else {
                awaitWritable($stream, $source->getToken());
            }
        } catch (OperationCancelledException $error) {
            $reason = $source->getToken()->getReason();

            if ($reason instanceof TimeoutException) {
                throw $reason;
            }

            throw $error;
        } finally {
            $timer->cancel();
        }
    }
}
