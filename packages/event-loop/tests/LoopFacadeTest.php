<?php

declare(strict_types=1);

namespace Renesans\EventLoop\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\EventLoop\SignalWatcher;
use Time\Duration;

final class LoopFacadeTest extends TestCase
{
    protected function setUp(): void
    {
        Loop::reset();
    }

    protected function tearDown(): void
    {
        Loop::reset();
    }

    #[Test]
    public function getReturnsSameDefaultInstance(): void
    {
        $first = Loop::get();
        $second = Loop::get();

        $this->assertSame($first, $second);

        Loop::reset();
        $third = Loop::get();

        $this->assertNotSame($first, $third);
    }

    #[Test]
    public function setReplacesDefaultInstance(): void
    {
        $custom = new EventLoop();
        Loop::set($custom);

        $this->assertSame($custom, Loop::get());

        Loop::reset();
        $this->assertNotSame($custom, Loop::get());
    }

    #[Test]
    public function proxyQueuesAndTimers(): void
    {
        $order = [];

        Loop::queue(static function () use (&$order): void {
            $order[] = 'queue';
        });
        Loop::defer(static function (string $value) use (&$order): void {
            $order[] = $value;
        }, 'defer');
        Loop::delay(0, static function () use (&$order): void {
            $order[] = 'delay';
        });

        $this->assertTrue(Loop::runOnce());
        $this->assertSame(['queue', 'delay', 'defer'], $order);
    }

    #[Test]
    public function proxyRepeatAndRun(): void
    {
        $count = 0;
        $timer = null;

        $timer = Loop::repeat(0.005, static function () use (&$count, &$timer): void {
            $count++;

            if ($count === 2) {
                $timer?->cancel();
            }
        });

        Loop::run();

        $this->assertSame(2, $count);
        $this->assertTrue(Loop::get()->isIdle());
    }

    #[Test]
    public function proxyRunStopAndIsRunning(): void
    {
        $inside = null;

        Loop::queue(static function () use (&$inside): void {
            $inside = Loop::isRunning();
            Loop::stop();
        });

        Loop::run();

        $this->assertTrue($inside);
        $this->assertFalse(Loop::isRunning());
    }

    #[Test]
    public function proxyStreamMethods(): void
    {
        $pair = \stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
        $this->assertIsArray($pair);
        $received = '';
        $writeFired = false;

        try {
            $watcher = Loop::onStream(
                $pair[1],
                static function (mixed $stream) use (&$received): void {
                    $received .= \fread($stream, 1024);
                },
                static function (mixed $stream, $w) use (&$writeFired): void {
                    $writeFired = true;
                    $w->cancel();
                },
            );

            $this->assertTrue($watcher->isReadable());
            $this->assertTrue($watcher->isWritable());

            \fwrite($pair[0], 'facade');
            Loop::run();

            $this->assertSame('facade', $received);
            $this->assertTrue($writeFired);
        } finally {
            \fclose($pair[0]);
            \fclose($pair[1]);
        }
    }

    #[Test]
    public function proxyReadableAndWritableMethods(): void
    {
        $pair = \stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
        $this->assertIsArray($pair);
        $readCalled = false;
        $writeCalled = false;

        try {
            $readWatcher = Loop::onReadable($pair[1], static function (mixed $stream) use (&$readCalled): void {
                $readCalled = true;
                \fread($stream, 1024);
            });
            $writeWatcher = Loop::onWritable($pair[1], static function (mixed $stream, $w) use (&$writeCalled): void {
                $writeCalled = true;
                $w->cancel();
            });

            $this->assertSame($readWatcher, $writeWatcher);
            \fwrite($pair[0], 'x');
            Loop::run();

            $this->assertTrue($readCalled);
            $this->assertTrue($writeCalled);
        } finally {
            \fclose($pair[0]);
            \fclose($pair[1]);
        }
    }

    #[Test]
    public function proxySignalMethod(): void
    {
        $received = [];
        $watcher = Loop::onSignal(\SIGUSR1, static function (int $signal, SignalWatcher $w) use (&$received): void {
            $received[] = $signal;
            $w->cancel();
        });

        $pid = \getmypid();
        $this->assertIsInt($pid);
        \posix_kill($pid, \SIGUSR1);
        $this->assertTrue(Loop::runOnce(Duration::fromMilliseconds(500)));
        $this->assertSame([\SIGUSR1], $received);
        $this->assertFalse($watcher->isActive());
        $this->assertTrue(Loop::get()->isIdle());
    }
}
