<?php

declare(strict_types=1);

namespace Renesans\EventLoop\Tests;

use Io\Poll\Context;
use Io\Poll\FailedPollWaitException;
use Io\Poll\Watcher;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Internal\PollWaiter;
use Time\Duration;

final class PollFailureTest extends TestCase
{
    #[Test]
    public function persistentPollFailureBacksOffInsteadOfSpinning(): void
    {
        $waiter = new class () implements PollWaiter {
            public int $calls = 0;

            /**
             * @return list<Watcher>
             */
            public function wait(Context $context, ?Duration $timeout, ?int $maxEvents): array
            {
                $this->calls++;
                throw new FailedPollWaitException('simulated poll failure');
            }
        };
        $sleeps = [];
        $errors = [];
        $pair = \stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
        $this->assertIsArray($pair);
        $loop = new EventLoop(
            sleeper: static function (int $nanoseconds) use (&$sleeps): void {
                $sleeps[] = $nanoseconds;
            },
            pollWaiter: $waiter,
        );
        $loop->setErrorHandler(static function (\Throwable $error) use (&$errors, $loop): void {
            $errors[] = $error;

            if (\count($errors) === 6) {
                $loop->stop();
            }
        });
        $watcher = $loop->onReadable($pair[0], static function (): void {
        });

        try {
            $loop->run();
        } finally {
            $watcher->cancel();
            \fclose($pair[0]);
            \fclose($pair[1]);
        }

        $this->assertSame(6, $waiter->calls);
        $this->assertCount(6, $errors);
        $this->assertInstanceOf(FailedPollWaitException::class, $errors[0]);
        $this->assertSame(6, $loop->getPollFailureCount());
        $this->assertSame(6, $loop->getConsecutivePollFailures());
        $this->assertSame(5, $loop->getPollBackoffCount());
        $this->assertSame(
            [1_000_000, 2_000_000, 4_000_000, 8_000_000, 16_000_000],
            $sleeps,
        );
    }

    #[Test]
    public function successfulPollResetsFailureState(): void
    {
        $waiter = new class () implements PollWaiter {
            public int $calls = 0;

            /**
             * @return list<Watcher>
             */
            public function wait(Context $context, ?Duration $timeout, ?int $maxEvents): array
            {
                $this->calls++;

                if ($this->calls === 1) {
                    throw new FailedPollWaitException('simulated poll failure');
                }

                return [];
            }
        };
        $sleeps = [];
        $pair = \stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
        $this->assertIsArray($pair);
        $loop = new EventLoop(
            sleeper: static function (int $nanoseconds) use (&$sleeps): void {
                $sleeps[] = $nanoseconds;
            },
            pollWaiter: $waiter,
        );
        $watcher = $loop->onReadable($pair[0], static function (): void {
        });

        try {
            $this->assertFalse($loop->runOnce());
            $this->assertSame(1, $loop->getPollFailureCount());
            $this->assertSame(1, $loop->getConsecutivePollFailures());
            $this->assertSame(1, $loop->getPollBackoffCount());
            $this->assertSame([1_000_000], $sleeps);

            $this->assertFalse($loop->runOnce());
            $this->assertSame(2, $waiter->calls);
            $this->assertSame(1, $loop->getPollFailureCount());
            $this->assertSame(0, $loop->getConsecutivePollFailures());
            $this->assertSame(1, $loop->getPollBackoffCount());
        } finally {
            $watcher->cancel();
            \fclose($pair[0]);
            \fclose($pair[1]);
        }
    }
}
