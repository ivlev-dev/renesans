<?php

declare(strict_types=1);

namespace Renesans\EventLoop\Tests;

use Io\Poll\Backend;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Exception\LoopAlreadyRunningException;
use Time\Duration;

final class LifecycleTest extends TestCase
{
    #[Test]
    public function emptyRunOnceReturnsFalse(): void
    {
        $loop = new EventLoop();

        $this->assertFalse($loop->runOnce());
        $this->assertFalse($loop->runOnce(Duration::fromMilliseconds(10)));
    }

    #[Test]
    public function runOnceExecutesMicrotask(): void
    {
        $loop = new EventLoop();
        $called = false;

        $loop->queue(static function () use (&$called): void {
            $called = true;
        });

        $this->assertTrue($loop->runOnce());
        $this->assertTrue($called);
        $this->assertFalse($loop->runOnce());
    }

    #[Test]
    public function runOnceRespectsTimeout(): void
    {
        $loop = new EventLoop();
        $state = new class () {
            public bool $called = false;
        };

        $timer = $loop->delay(0.05, static function () use ($state): void {
            $state->called = true;
        });

        $this->assertFalse($loop->runOnce(Duration::fromMilliseconds(5)));
        $this->assertFalse($state->called);
        $this->assertTrue($timer->isActive());

        $this->assertTrue($loop->runOnce(Duration::fromMilliseconds(500)));
        $this->assertTrue($state->called);
        $this->assertFalse($timer->isActive());
    }

    #[Test]
    public function runSetsRunningFlag(): void
    {
        $loop = new EventLoop();
        $insideRunning = null;

        $loop->queue(static function () use ($loop, &$insideRunning): void {
            $insideRunning = $loop->isRunning();
            $loop->stop();
        });

        $this->assertFalse($loop->isRunning());
        $loop->run();
        $this->assertTrue($insideRunning);
        $this->assertFalse($loop->isRunning());
    }

    #[Test]
    public function stopFromTimerStopsLoop(): void
    {
        $loop = new EventLoop();
        $order = [];

        $loop->delay(0, static function () use (&$order, $loop): void {
            $order[] = 'stop';
            $loop->stop();
        });
        $loop->delay(0.05, static function () use (&$order): void {
            $order[] = 'later';
        });

        $loop->run();

        $this->assertSame(['stop'], $order);
        $this->assertFalse($loop->isIdle());
    }

    #[Test]
    public function stopFromMicrotaskStopsLoop(): void
    {
        $loop = new EventLoop();
        $order = [];

        $loop->queue(static function () use (&$order, $loop): void {
            $order[] = 'first';
            $loop->stop();
        });
        $loop->queue(static function () use (&$order): void {
            $order[] = 'second';
        });

        $loop->run();

        $this->assertSame(['first'], $order);
    }

    #[Test]
    public function stopOutsideRunIsHarmless(): void
    {
        $loop = new EventLoop();
        $called = false;

        $loop->stop();
        $loop->delay(0, static function () use (&$called): void {
            $called = true;
        });

        $loop->run();

        $this->assertTrue($called);
        $this->assertTrue($loop->isIdle());
    }

    #[Test]
    public function nestedRunThrows(): void
    {
        $loop = new EventLoop();
        $caught = null;

        $loop->queue(static function () use ($loop, &$caught): void {
            try {
                $loop->run();
            } catch (\Throwable $error) {
                $caught = $error;
            }
        });

        $loop->run();

        $this->assertInstanceOf(LoopAlreadyRunningException::class, $caught);
        $this->assertFalse($loop->isRunning());
    }

    #[Test]
    public function errorHandlerCatchesCallbackException(): void
    {
        $loop = new EventLoop();
        $caught = null;
        $order = [];

        $loop->setErrorHandler(static function (\Throwable $error) use (&$caught): void {
            $caught = $error->getMessage();
        });

        $loop->queue(static function (): void {
            throw new \RuntimeException('boom');
        });
        $loop->queue(static function () use (&$order): void {
            $order[] = 'after';
        });

        $loop->run();

        $this->assertSame('boom', $caught);
        $this->assertSame(['after'], $order);
        $this->assertTrue($loop->isIdle());
    }

    #[Test]
    public function errorHandlerCatchesTimerException(): void
    {
        $loop = new EventLoop();
        $caught = null;

        $loop->setErrorHandler(static function (\Throwable $error) use (&$caught): void {
            $caught = $error->getMessage();
        });

        $loop->delay(0, static function (): void {
            throw new \LogicException('timer failed');
        });

        $loop->run();

        $this->assertSame('timer failed', $caught);
        $this->assertTrue($loop->isIdle());
    }

    #[Test]
    public function errorHandlerExceptionPropagates(): void
    {
        $loop = new EventLoop();
        $loop->setErrorHandler(static function (\Throwable $error): void {
            throw new \LogicException('handler failed', 0, $error);
        });
        $loop->queue(static function (): void {
            throw new \RuntimeException('original');
        });

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('handler failed');
        $loop->run();
    }

    #[Test]
    public function exceptionWithoutHandlerPropagatesAndResetsState(): void
    {
        $loop = new EventLoop();
        $caught = null;

        $loop->queue(static function (): void {
            throw new \RuntimeException('boom');
        });

        try {
            $loop->run();
            $this->fail('Exception was not thrown');
        } catch (\RuntimeException $error) {
            $caught = $error->getMessage();
        }

        $this->assertSame('boom', $caught);
        $this->assertFalse($loop->isRunning());

        $called = false;
        $loop->queue(static function () use (&$called): void {
            $called = true;
        });
        $loop->run();
        $this->assertTrue($called);
    }

    #[Test]
    public function isIdleTracksQueuesAndTimers(): void
    {
        $loop = new EventLoop();
        $this->assertTrue($loop->isIdle());

        $loop->queue(static function (): void {
        });
        $this->assertFalse($loop->isIdle());
        $loop->runOnce();
        $this->assertTrue($loop->isIdle());

        $loop->defer(static function (): void {
        });
        $this->assertFalse($loop->isIdle());
        $loop->runOnce();
        $this->assertTrue($loop->isIdle());

        $timer = $loop->delay(1, static function (): void {
        });
        $this->assertFalse($loop->isIdle());
        $timer->cancel();
        $this->assertTrue($loop->isIdle());
    }

    #[Test]
    public function isIdleTracksStreamsAndSignals(): void
    {
        $loop = new EventLoop();
        $pair = \stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
        $this->assertIsArray($pair);

        try {
            $streamWatcher = $loop->onReadable($pair[1], static function (): void {
            });
            $this->assertFalse($loop->isIdle());
            $streamWatcher->cancel();
            $this->assertTrue($loop->isIdle());

            $signalWatcher = $loop->onSignal(\SIGUSR1, static function (): void {
            });
            $this->assertFalse($loop->isIdle());
            $signalWatcher->cancel();
            $this->assertTrue($loop->isIdle());
        } finally {
            \fclose($pair[0]);
            \fclose($pair[1]);
        }
    }

    #[Test]
    public function getBackendReturnsContextBackend(): void
    {
        $loop = new EventLoop();
        $backend = $loop->getBackend();

        $this->assertInstanceOf(Backend::class, $backend);
        $this->assertSame($backend, $loop->getBackend());
    }
}
