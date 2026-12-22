<?php

declare(strict_types=1);

namespace Renesans\MongoDb\Internal;

use Renesans\Coroutine\CancellationSource;
use Renesans\Coroutine\Coroutine;
use Renesans\Coroutine\Exception\OperationCancelledException;
use Renesans\EventLoop\Loop;
use Renesans\MongoDb\Exception\ConnectionException;

use function Renesans\Coroutine\awaitReadable;
use function Renesans\Coroutine\awaitWritable;

/**
 * @internal
 */
final class Io
{
    /**
     * @param resource $stream
     */
    public static function await(
        bool $readable,
        mixed $stream,
        ?int $deadline,
        string $message = 'MongoDB I/O timed out',
    ): void {
        if ($deadline === null) {
            try {
                if ($readable) {
                    awaitReadable($stream);
                } else {
                    awaitWritable($stream);
                }
            } catch (OperationCancelledException $error) {
                throw new ConnectionException($message, 0, $error);
            }

            return;
        }

        $remaining = $deadline - \hrtime(true);

        if ($remaining <= 0) {
            throw new ConnectionException($message);
        }

        $source = new CancellationSource();
        $loop = Coroutine::getCurrent()?->getLoop() ?? Loop::get();
        $timer = $loop->delay($remaining / 1_000_000_000, static function () use ($source, $message): void {
            if (!$source->isCancelled()) {
                $source->cancel(new ConnectionException($message));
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

            if ($reason instanceof ConnectionException) {
                throw $reason;
            }

            throw new ConnectionException($message, 0, $error);
        } finally {
            $timer->cancel();
        }
    }
}
