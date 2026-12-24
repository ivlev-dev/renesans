<?php

declare(strict_types=1);

namespace Renesans\EventLoop\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\EventLoop\EventLoop;
use Time\Duration;

final class TickBehaviorTest extends TestCase
{
    /** @var list<resource> */
    private array $streams = [];

    protected function tearDown(): void
    {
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
    private function createPair(): array
    {
        $pair = \stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
        $this->assertIsArray($pair);
        $this->streams[] = $pair[0];
        $this->streams[] = $pair[1];

        return [$pair[0], $pair[1]];
    }

    #[Test]
    public function tickRunsMicrotasksTimersStreamsAndDeferredInOrder(): void
    {
        [$client, $server] = $this->createPair();
        $loop = new EventLoop();
        $order = [];

        $loop->queue(static function () use (&$order, $loop): void {
            $order[] = 'microtask';
            $loop->delay(0, static function () use (&$order): void {
                $order[] = 'timer-from-microtask';
            });
            $loop->defer(static function () use (&$order): void {
                $order[] = 'deferred';
            });
        });
        $loop->delay(0, static function () use (&$order): void {
            $order[] = 'timer-initial';
        });
        $watcher = $loop->onReadable($server, static function (mixed $stream) use (&$order): void {
            $order[] = 'stream-read';
            \fread($stream, 1024);
        }, true);

        \fwrite($client, 'payload');

        $this->assertTrue($loop->runOnce());
        $this->assertSame(
            ['microtask', 'timer-initial', 'timer-from-microtask', 'stream-read', 'deferred'],
            $order,
        );
        $this->assertFalse($watcher->isActive());
        $this->assertTrue($loop->isIdle());
    }

    #[Test]
    public function microtaskErrorsGoToHandlerAndRemainingCallbacksRun(): void
    {
        $loop = new EventLoop();
        $errors = [];
        $order = [];
        $loop->setErrorHandler(static function (\Throwable $error) use (&$errors): void {
            $errors[] = $error->getMessage();
        });

        $loop->queue(static function () use (&$order): void {
            $order[] = 'first';
            throw new \RuntimeException('microtask-boom');
        });
        $loop->queue(static function () use (&$order): void {
            $order[] = 'second';
        });

        $this->assertTrue($loop->runOnce());
        $this->assertSame(['first', 'second'], $order);
        $this->assertSame(['microtask-boom'], $errors);
        $this->assertTrue($loop->isIdle());
    }

    #[Test]
    public function deferredErrorsGoToHandlerAndRemainingCallbacksRun(): void
    {
        $loop = new EventLoop();
        $errors = [];
        $order = [];
        $loop->setErrorHandler(static function (\Throwable $error) use (&$errors): void {
            $errors[] = $error->getMessage();
        });

        $loop->defer(static function () use (&$order): void {
            $order[] = 'first';
            throw new \RuntimeException('deferred-boom');
        });
        $loop->defer(static function () use (&$order): void {
            $order[] = 'second';
        });

        $this->assertTrue($loop->runOnce());
        $this->assertSame(['first', 'second'], $order);
        $this->assertSame(['deferred-boom'], $errors);
        $this->assertTrue($loop->isIdle());
    }

    #[Test]
    public function deferredBatchLimitLeavesRemainingCallbacksForNextTick(): void
    {
        $loop = new EventLoop();
        $called = 0;

        for ($i = 0; $i < 1100; $i++) {
            $loop->defer(static function () use (&$called): void {
                $called++;
            });
        }

        $this->assertTrue($loop->runOnce());
        $this->assertSame(1024, $called);
        $this->assertFalse($loop->isIdle());

        $this->assertTrue($loop->runOnce());
        $this->assertSame(1100, $called);
        $this->assertTrue($loop->isIdle());
    }

    #[Test]
    public function streamCallbackErrorGoesToHandlerAndOneShotStillCancels(): void
    {
        [$client, $server] = $this->createPair();
        $loop = new EventLoop();
        $errors = [];
        $loop->setErrorHandler(static function (\Throwable $error) use (&$errors): void {
            $errors[] = $error->getMessage();
        });

        $watcher = $loop->onReadable($server, static function (mixed $stream): void {
            \fread($stream, 1024);
            throw new \RuntimeException('stream-boom');
        }, true);

        \fwrite($client, 'x');

        $this->assertTrue($loop->runOnce());
        $this->assertSame(['stream-boom'], $errors);
        $this->assertFalse($watcher->isActive());
        $this->assertTrue($loop->isIdle());
    }

    #[Test]
    public function stopInsideDeferredStopsCurrentBatchAndKeepsRemaining(): void
    {
        $loop = new EventLoop();
        $order = [];

        $loop->defer(static function () use (&$order, $loop): void {
            $order[] = 'first';
            $loop->stop();
        });
        $loop->defer(static function () use (&$order): void {
            $order[] = 'second';
        });
        $loop->defer(static function () use (&$order): void {
            $order[] = 'third';
        });

        $this->assertTrue($loop->runOnce());
        $this->assertSame(['first'], $order);
        $this->assertFalse($loop->isIdle());

        $this->assertTrue($loop->runOnce());
        $this->assertSame(['first', 'second', 'third'], $order);
        $this->assertTrue($loop->isIdle());
    }

    #[Test]
    public function stopInsideDueTimerBatchKeepsRemainingTimerForNextRun(): void
    {
        $loop = new EventLoop();
        $order = [];

        $loop->delay(0, static function () use (&$order, $loop): void {
            $order[] = 'stop';
            $loop->stop();
        });
        $loop->delay(0, static function () use (&$order): void {
            $order[] = 'after';
        });

        $this->assertTrue($loop->runOnce());
        $this->assertSame(['stop'], $order);
        $this->assertFalse($loop->isIdle());

        $this->assertTrue($loop->runOnce());
        $this->assertSame(['stop', 'after'], $order);
        $this->assertTrue($loop->isIdle());
    }

    #[Test]
    public function stopInsideStreamCallbackSkipsDeferredUntilNextTick(): void
    {
        [$client, $server] = $this->createPair();
        $loop = new EventLoop();
        $order = [];

        $watcher = $loop->onReadable($server, static function (mixed $stream) use (&$order, $loop): void {
            $order[] = 'stream';
            \fread($stream, 1024);
            $loop->stop();
        }, true);
        $loop->defer(static function () use (&$order): void {
            $order[] = 'deferred';
        });

        \fwrite($client, 'x');

        $this->assertTrue($loop->runOnce(Duration::fromMilliseconds(100)));
        $this->assertSame(['stream'], $order);
        $this->assertFalse($watcher->isActive());
        $this->assertFalse($loop->isIdle());

        $this->assertTrue($loop->runOnce());
        $this->assertSame(['stream', 'deferred'], $order);
        $this->assertTrue($loop->isIdle());
    }

    #[Test]
    public function signalCallbackErrorGoesToHandler(): void
    {
        if (!\extension_loaded('pcntl') || !\function_exists('pcntl_signal') || !\function_exists('posix_kill')) {
            $this->markTestSkipped('pcntl/posix extensions are required for signal dispatch');
        }

        $loop = new EventLoop();
        $errors = [];
        $seen = [];
        $loop->setErrorHandler(static function (\Throwable $error) use (&$errors): void {
            $errors[] = $error->getMessage();
        });

        $watcher = null;
        $watcher = $loop->onSignal(\SIGUSR1, static function (int $signal) use (&$seen, &$watcher): void {
            $seen[] = $signal;
            $watcher?->cancel();
            throw new \RuntimeException('signal-boom');
        });

        $pid = \getmypid();
        $this->assertIsInt($pid);
        \posix_kill($pid, \SIGUSR1);

        $this->assertTrue($loop->runOnce(Duration::fromMilliseconds(1000)));
        $this->assertSame([\SIGUSR1], $seen);
        $this->assertSame(['signal-boom'], $errors);
        $this->assertFalse($watcher->isActive());
        $this->assertTrue($loop->isIdle());
    }
}
