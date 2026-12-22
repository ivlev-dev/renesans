<?php

declare(strict_types=1);

namespace Renesans\EventLoop\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\SignalWatcher;
use Time\Duration;

final class SignalsTest extends TestCase
{
    private static function sendSignal(int $signal): void
    {
        $pid = \getmypid();
        self::assertIsInt($pid);
        \posix_kill($pid, $signal);
    }

    #[Test]
    public function signalDeliveredDuringRun(): void
    {
        $loop = new EventLoop();
        $received = [];
        $watcher = null;

        $watcher = $loop->onSignal(\SIGUSR1, static function (int $signal, SignalWatcher $w) use (&$received, $loop): void {
            $received[] = $signal;
            $w->cancel();
            $loop->stop();
        });

        $guard = $loop->delay(1.0, static function () use ($loop): void {
            $loop->stop();
        });

        self::sendSignal(\SIGUSR1);
        $loop->run();

        $this->assertSame([\SIGUSR1], $received);
        $this->assertFalse($watcher->isActive());
        $this->assertSame([\SIGUSR1], $watcher->getSignals());

        $guard->cancel();
        $this->assertTrue($loop->isIdle());
    }

    #[Test]
    public function signalDeliveredDuringRunOnce(): void
    {
        $loop = new EventLoop();
        $received = [];
        $watcher = null;

        $watcher = $loop->onSignal(\SIGUSR1, static function (int $signal, SignalWatcher $w) use (&$received): void {
            $received[] = $signal;
            $w->cancel();
        });

        $this->assertFalse($loop->isIdle());

        self::sendSignal(\SIGUSR1);
        $result = $loop->runOnce(Duration::fromMilliseconds(500));

        $this->assertTrue($result);
        $this->assertSame([\SIGUSR1], $received);
        $this->assertFalse($watcher->isActive());
        $this->assertTrue($loop->isIdle());
    }

    #[Test]
    public function signalDeliveredFromTimerDuringRunOnce(): void
    {
        $loop = new EventLoop();
        $received = [];
        $watcher = $loop->onSignal(\SIGUSR1, static function (int $signal, SignalWatcher $w) use (&$received): void {
            $received[] = $signal;
            $w->cancel();
        });

        $loop->delay(0.005, static function (): void {
            self::sendSignal(\SIGUSR1);
        });

        $result = $loop->runOnce(Duration::fromMilliseconds(500));

        $this->assertTrue($result);
        $this->assertSame([\SIGUSR1], $received);
        $this->assertFalse($watcher->isActive());
        $this->assertTrue($loop->isIdle());
    }

    #[Test]
    public function multipleWatchersOnSameSignal(): void
    {
        $loop = new EventLoop();
        $first = 0;
        $second = 0;

        $watcherA = $loop->onSignal(\SIGUSR1, static function (int $signal, SignalWatcher $w) use (&$first): void {
            $first++;
        });
        $watcherB = $loop->onSignal(\SIGUSR1, static function (int $signal, SignalWatcher $w) use (&$second): void {
            $second++;
        });

        $guard = $loop->delay(1.0, static function () use ($loop): void {
            $loop->stop();
        });

        self::sendSignal(\SIGUSR1);
        $loop->runOnce(Duration::fromMilliseconds(500));

        $this->assertSame(1, $first);
        $this->assertSame(1, $second);

        $watcherA->cancel();
        $this->assertFalse($watcherA->isActive());
        $this->assertTrue($watcherB->isActive());
        $this->assertFalse($loop->isIdle());

        self::sendSignal(\SIGUSR1);
        $loop->runOnce(Duration::fromMilliseconds(500));

        $this->assertSame(1, $first);
        $this->assertSame(2, $second);

        $watcherB->cancel();
        $guard->cancel();
        $this->assertFalse($watcherB->isActive());
        $this->assertTrue($loop->isIdle());
        $this->assertSame(\SIG_DFL, \pcntl_signal_get_handler(\SIGUSR1));
    }

    #[Test]
    public function watcherSupportsMultipleSignals(): void
    {
        $loop = new EventLoop();
        $received = [];
        $watcher = $loop->onSignal([\SIGUSR1, \SIGUSR2], static function (int $signal, SignalWatcher $w) use (&$received): void {
            $received[] = $signal;
        });

        $this->assertSame([\SIGUSR1, \SIGUSR2], $watcher->getSignals());

        self::sendSignal(\SIGUSR1);
        self::sendSignal(\SIGUSR2);
        $loop->runOnce(Duration::fromMilliseconds(500));

        $this->assertSame([\SIGUSR1, \SIGUSR2], $received);

        $watcher->cancel();
        $this->assertTrue($loop->isIdle());
        $this->assertSame(\SIG_DFL, \pcntl_signal_get_handler(\SIGUSR1));
        $this->assertSame(\SIG_DFL, \pcntl_signal_get_handler(\SIGUSR2));
    }

    #[Test]
    public function cancelPreventsDelivery(): void
    {
        $loop = new EventLoop();
        $received = [];
        $watcher = $loop->onSignal(\SIGUSR1, static function (int $signal, SignalWatcher $w): void {
        });

        $keepAlive = $loop->onSignal(\SIGUSR2, static function (int $signal, SignalWatcher $w) use (&$received): void {
            $received[] = $signal;
            $w->cancel();
        });

        $watcher->cancel();
        $this->assertFalse($watcher->isActive());

        self::sendSignal(\SIGUSR2);
        $loop->runOnce(Duration::fromMilliseconds(500));

        $this->assertSame([\SIGUSR2], $received);
        $this->assertFalse($keepAlive->isActive());
        $this->assertTrue($loop->isIdle());
    }

    #[Test]
    public function invalidSignalThrows(): void
    {
        $loop = new EventLoop();
        $thrown = 0;

        foreach ([0, -1, 65, 1000] as $signal) {
            try {
                $loop->onSignal($signal, static function (): void {
                });
            } catch (\InvalidArgumentException) {
                $thrown++;
            }
        }

        $this->assertSame(4, $thrown);
        $this->assertTrue($loop->isIdle());
    }

    #[Test]
    public function emptySignalArrayThrows(): void
    {
        $loop = new EventLoop();

        $this->expectException(\InvalidArgumentException::class);
        $loop->onSignal([], static function (): void {
        });
    }

    #[Test]
    public function nonIntegerSignalElementThrows(): void
    {
        $loop = new EventLoop();

        $this->expectException(\InvalidArgumentException::class);
        (new \ReflectionMethod($loop, 'onSignal'))->invoke($loop, ['SIGUSR1'], static function (): void {
        });
    }

    #[Test]
    public function signalDuringBlockedPollWaitDoesNotThrowAndStopsLoop(): void
    {
        $child = \pcntl_fork();

        if ($child === 0) {
            \usleep(50000);
            \posix_kill(\posix_getppid(), \SIGUSR1);
            exit(0);
        }

        $loop = new EventLoop();
        $received = [];
        $watcher = $loop->onSignal(\SIGUSR1, static function (int $signal, SignalWatcher $w) use (&$received, $loop): void {
            $received[] = $signal;
            $w->cancel();
            $loop->stop();
        });
        $guard = $loop->delay(2.0, static function () use ($loop): void {
            $loop->stop();
        });

        try {
            $loop->run();
        } finally {
            if ($child > 0) {
                $status = 0;
                \pcntl_waitpid($child, $status, 0);
            }

            $guard->cancel();
        }

        $this->assertSame([\SIGUSR1], $received);
        $this->assertFalse($watcher->isActive());
        $this->assertTrue($loop->isIdle());
    }

    #[Test]
    public function signalDuringBlockedPollWaitStopsRunOnceWithoutException(): void
    {
        $child = \pcntl_fork();

        if ($child === 0) {
            \usleep(50000);
            \posix_kill(\posix_getppid(), \SIGUSR2);
            exit(0);
        }

        $loop = new EventLoop();
        $received = [];
        $loop->onSignal(\SIGUSR2, static function (int $signal, SignalWatcher $w) use (&$received): void {
            $received[] = $signal;
            $w->cancel();
        });

        try {
            $result = $loop->runOnce(Duration::fromMilliseconds(2000));
        } finally {
            if ($child > 0) {
                $status = 0;
                \pcntl_waitpid($child, $status, 0);
            }
        }

        $this->assertTrue($result);
        $this->assertSame([\SIGUSR2], $received);
        $this->assertTrue($loop->isIdle());
    }
}
