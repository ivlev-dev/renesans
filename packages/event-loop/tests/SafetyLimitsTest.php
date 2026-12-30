<?php

declare(strict_types=1);

namespace Renesans\EventLoop\Tests;

use Io\Poll\Backend;
use Io\Poll\Context;
use Io\Poll\FailedPollOperationException;
use Io\Poll\FailedPollWaitException;
use Io\Poll\Watcher;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Exception\LimitExceededException;
use Renesans\EventLoop\Internal\PollWaiter;
use Renesans\EventLoop\Loop;
use Renesans\EventLoop\SignalWatcher;
use Time\Duration;

final class SafetyLimitsTest extends TestCase
{
    /** @var list<resource> */
    private array $streams = [];

    protected function tearDown(): void
    {
        Loop::reset();

        foreach ($this->streams as $stream) {
            if (\is_resource($stream)) {
                \fclose($stream);
            }
        }

        $this->streams = [];
    }

    /**
     * @return array{resource, resource}
     */
    private function pair(): array
    {
        $pair = \stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
        $this->assertIsArray($pair);
        $this->streams[] = $pair[0];
        $this->streams[] = $pair[1];

        return [$pair[0], $pair[1]];
    }

    #[Test]
    public function signalsAreRoutedToAllLoopsAndRestoredAfterLastWatcher(): void
    {
        $signal = \SIGUSR2;
        $previous = \pcntl_signal_get_handler($signal);
        $previousAsync = \pcntl_async_signals();
        $loopA = new EventLoop();
        $loopB = new EventLoop();
        $seenA = [];
        $seenB = [];

        $watcherA = $loopA->onSignal($signal, static function (int $received) use (&$seenA): void {
            $seenA[] = $received;
        });
        $watcherB = $loopB->onSignal($signal, static function (int $received) use (&$seenB): void {
            $seenB[] = $received;
        });

        $pid = \getmypid();
        $this->assertIsInt($pid);
        \posix_kill($pid, $signal);
        $loopA->runOnce(Duration::fromMilliseconds(200));
        $loopB->runOnce(Duration::fromMilliseconds(200));
        $this->assertSame([$signal], $seenA);
        $this->assertSame([$signal], $seenB);

        $watcherA->cancel();
        $this->assertTrue($watcherB->isActive());
        \posix_kill($pid, $signal);
        $loopA->runOnce(Duration::fromMilliseconds(50));
        $loopB->runOnce(Duration::fromMilliseconds(200));
        $this->assertSame([$signal], $seenA);
        $this->assertCount(2, $seenB);

        $watcherB->cancel();
        $this->assertSame($previous, \pcntl_signal_get_handler($signal));
        $this->assertSame($previousAsync, \pcntl_async_signals());
        @\pcntl_signal($signal, \SIG_DFL);
        @\pcntl_async_signals($previousAsync);
    }

    #[Test]
    public function canceledWatcherReleasesCallbacksWhileWatcherIsStillReferenced(): void
    {
        [$client, $server] = $this->pair();
        $loop = new EventLoop();
        $payload = new \stdClass();
        $weak = \WeakReference::create($payload);
        $watcher = $loop->onReadable($server, static function () use ($payload): void {
            $payload->called = true;
        });
        $watcher->cancel();
        unset($payload);
        $this->assertNull($weak->get());
        $this->assertFalse($watcher->isActive());
        $this->assertSame($server, $watcher->getStream());
        $this->assertFalse($watcher->isReadable());

        $payload = new \stdClass();
        $weak = \WeakReference::create($payload);
        $signalWatcher = $loop->onSignal(\SIGUSR1, static function () use ($payload): void {
            $payload->called = true;
        });
        $signalWatcher->cancel();
        unset($payload);
        $this->assertNull($weak->get());
        $this->assertFalse($signalWatcher->isActive());
    }

    #[Test]
    public function delayAndRepeatRejectNonFiniteAndOverflowingValues(): void
    {
        $loop = new EventLoop();
        $values = [\NAN, \INF, -\INF, 1.0e13, 9_223_372_037];

        foreach ($values as $value) {
            try {
                $loop->delay($value, static function (): void {
                });
                $this->fail('Accepted invalid delay');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }

            try {
                $loop->repeat($value, static function (): void {
                });
                $this->fail('Accepted invalid repeat interval');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertTrue($loop->isIdle());
    }

    #[Test]
    public function signalsRejectNonIntegerAndUncatchableSignals(): void
    {
        $loop = new EventLoop();
        $values = [['10'], [\SIGKILL], [\SIGSTOP], ['SIGUSR1']];

        foreach ($values as $signals) {
            try {
                $method = new \ReflectionMethod($loop, 'onSignal');
                $method->invoke($loop, $signals, static function (): void {
                });
                $this->fail('Accepted invalid signal list');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertTrue($loop->isIdle());
    }

    #[Test]
    public function interruptedPollWaitDoesNotCountAsFailure(): void
    {
        $waiter = new class () implements PollWaiter {
            public int $calls = 0;

            public function wait(Context $context, ?Duration $timeout, ?int $maxEvents): array
            {
                $this->calls++;

                if ($this->calls === 1) {
                    throw new FailedPollWaitException('interrupted', FailedPollOperationException::ERROR_INTERRUPTED);
                }

                return [];
            }
        };
        $sleeps = [];
        $errors = [];
        $pair = $this->pair();
        $loop = new EventLoop(
            sleeper: static function (int $nanoseconds) use (&$sleeps): void {
                $sleeps[] = $nanoseconds;
            },
            pollWaiter: $waiter,
        );
        $loop->setErrorHandler(static function (\Throwable $error) use (&$errors): void {
            $errors[] = $error;
        });
        $watcher = $loop->onReadable($pair[0], static function (): void {
        });

        $this->assertFalse($loop->runOnce());
        $this->assertSame([], $errors);
        $this->assertSame([], $sleeps);
        $this->assertSame(0, $loop->getPollFailureCount());
        $this->assertSame(0, $loop->getPollBackoffCount());
        $this->assertTrue($watcher->isActive());
        $watcher->cancel();
    }

    #[Test]
    public function configurableLimitsGuardWatchersTimersAndQueues(): void
    {
        [$client, $server] = $this->pair();
        $loop = new EventLoop(
            maxTimers: 1,
            maxStreamWatchers: 1,
            maxQueuedCallbacks: 1,
            timerBatchLimit: 2,
        );

        $loop->delay(0, static function (): void {
        });

        try {
            $loop->delay(0, static function (): void {
            });
            $this->fail('Timer limit not enforced');
        } catch (LimitExceededException) {
            $this->addToAssertionCount(1);
        }

        $loop->queue(static function (): void {
        });

        try {
            $loop->queue(static function (): void {
            });
            $this->fail('Queue limit not enforced');
        } catch (LimitExceededException) {
            $this->addToAssertionCount(1);
        }

        $watcher = $loop->onReadable($server, static function (): void {
        });

        try {
            $loop->onWritable($client, static function (): void {
            });
            $this->fail('Watcher limit not enforced');
        } catch (LimitExceededException) {
            $this->addToAssertionCount(1);
        }

        $watcher->cancel();
        $loop->runOnce();

        $loop = new EventLoop(timerBatchLimit: 2);
        $fired = 0;

        for ($i = 0; $i < 5; $i++) {
            $loop->delay(0, static function () use (&$fired): void {
                $fired++;
            });
        }

        $this->assertTrue($loop->runOnce());
        $this->assertSame(2, $fired);
        $this->assertTrue($loop->runOnce());
        $this->assertSame(4, $fired);
        $this->assertTrue($loop->runOnce());
        $this->assertSame(5, $fired);
        $this->assertTrue($loop->isIdle());
    }

    #[Test]
    public function callbacksRunWithDispatcherLoopContext(): void
    {
        Loop::reset();
        $loop = new EventLoop();
        $seen = [];

        $loop->queue(static function () use ($loop, &$seen): void {
            $seen[] = Loop::get() === $loop;
        });
        $loop->delay(0, static function () use ($loop, &$seen): void {
            $seen[] = Loop::get() === $loop;
        });
        $loop->defer(static function () use ($loop, &$seen): void {
            $seen[] = Loop::get() === $loop;
        });

        $loop->run();
        $this->assertSame([true, true, true], $seen);
        Loop::reset();
    }

    #[Test]
    public function runOnceInsideRunningLoopThrows(): void
    {
        $loop = new EventLoop();
        $error = null;
        $loop->queue(static function () use ($loop, &$error): void {
            try {
                $loop->runOnce();
            } catch (\Throwable $caught) {
                $error = $caught;
            }
        });
        $loop->run();
        $this->assertInstanceOf(\Renesans\EventLoop\Exception\LoopAlreadyRunningException::class, $error);
    }
}
