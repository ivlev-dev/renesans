<?php

declare(strict_types=1);

namespace Renesans\Http\Client\Internal;

use Renesans\Coroutine\CancellationSource;
use Renesans\Coroutine\Coroutine;
use Renesans\Coroutine\Exception\OperationCancelledException;
use Renesans\Coroutine\Exception\StreamClosedException;
use Renesans\EventLoop\Loop;

use function Renesans\Coroutine\awaitReadable;
use function Renesans\Coroutine\awaitWritable;

final class Io
{
    /**
     * @param resource $stream
     */
    public static function await(
        bool $readable,
        mixed $stream,
        ?int $deadline,
        string $message = 'I/O timed out',
    ): void {
        if ($deadline === null) {
            try {
                if ($readable) {
                    awaitReadable($stream);
                } else {
                    awaitWritable($stream);
                }
            } catch (OperationCancelledException $error) {
                throw new TransportException($message, false, $error);
            } catch (StreamClosedException $error) {
                throw new TransportException($message, false, $error);
            }

            return;
        }

        $remaining = $deadline - \hrtime(true);

        if ($remaining <= 0) {
            throw new TransportException($message, true);
        }

        $source = new CancellationSource();
        $loop = Coroutine::getCurrent()?->getLoop() ?? Loop::get();
        $timer = $loop->delay($remaining / 1_000_000_000, static function () use ($source, $message): void {
            if (!$source->isCancelled()) {
                $source->cancel(new TransportException($message, true));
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

            if ($reason instanceof TransportException) {
                throw $reason;
            }

            throw new TransportException($message, false, $error);
        } catch (StreamClosedException $error) {
            throw new TransportException($message, false, $error);
        } finally {
            $timer->cancel();
        }
    }
}
