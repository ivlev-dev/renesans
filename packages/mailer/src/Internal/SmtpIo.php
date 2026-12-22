<?php

declare(strict_types=1);

namespace Renesans\Mailer\Internal;

use Renesans\Coroutine\CancellationSource;
use Renesans\Coroutine\Coroutine;
use Renesans\Coroutine\Exception\OperationCancelledException;
use Renesans\EventLoop\Loop;
use Renesans\Mailer\Exception\TransportException;

use function Renesans\Coroutine\awaitReadable;
use function Renesans\Coroutine\awaitWritable;

final class SmtpIo
{
    /**
     * @param resource $stream
     */
    public static function await(bool $readable, mixed $stream, int $deadline, string $stage): void
    {
        $remaining = $deadline - hrtime(true);

        if ($remaining <= 0) {
            throw new TransportException('SMTP ' . $stage . ' timed out', $stage);
        }

        $source = new CancellationSource();
        $loop = Coroutine::getCurrent()?->getLoop() ?? Loop::get();
        $timer = $loop->delay($remaining / 1_000_000_000, static function () use ($source, $stage): void {
            if (!$source->isCancelled()) {
                $source->cancel(new TransportException('SMTP ' . $stage . ' timed out', $stage));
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

            throw new TransportException('SMTP ' . $stage . ' I/O failed', $stage, $error);
        } finally {
            $timer->cancel();
        }
    }
}
