<?php

declare(strict_types=1);

namespace Renesans\EventLoop\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\EventLoop\EventLoop;

final class MemoryGcTest extends TestCase
{
    #[Test]
    public function timerCallbackIsReleasedAfterFiring(): void
    {
        $loop = new EventLoop();
        $payload = new \stdClass();
        $weak = \WeakReference::create($payload);
        $loop->delay(0, static function () use ($payload): void {
            $payload->fired = true;
        });
        $loop->run();
        $this->assertTrue($payload->fired);
        unset($payload);
        $this->assertNull($weak->get());
    }

    #[Test]
    public function canceledTimerReleasesCallbackImmediately(): void
    {
        $loop = new EventLoop();
        $payload = new \stdClass();
        $weak = \WeakReference::create($payload);
        $timer = $loop->delay(10, static function () use ($payload): void {
            $payload->fired = true;
        });
        $timer->cancel();
        unset($payload, $timer);
        $this->assertNull($weak->get());
        $this->assertTrue($loop->isIdle());
    }

    #[Test]
    public function deferAndQueueReleaseArgumentsAfterRun(): void
    {
        $loop = new EventLoop();
        $deferPayload = new \stdClass();
        $deferWeak = \WeakReference::create($deferPayload);
        $queuePayload = new \stdClass();
        $queueWeak = \WeakReference::create($queuePayload);
        $calls = 0;
        $loop->defer(static function (object $value) use (&$calls): void {
            $calls += $value instanceof \stdClass ? 1 : 0;
        }, $deferPayload);
        $loop->queue(static function (object $value) use (&$calls): void {
            $calls += $value instanceof \stdClass ? 1 : 0;
        }, $queuePayload);
        unset($deferPayload, $queuePayload);
        $this->assertNotNull($deferWeak->get());
        $this->assertNotNull($queueWeak->get());
        $loop->run();
        $this->assertSame(2, $calls);
        $this->assertNull($deferWeak->get());
        $this->assertNull($queueWeak->get());
    }

    #[Test]
    public function canceledStreamWatcherReleasesCallbackAndStateWithoutGc(): void
    {
        $loop = new EventLoop();
        $pair = \stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
        $this->assertIsArray($pair);
        $payload = new \stdClass();
        $weak = \WeakReference::create($payload);
        $watcher = $loop->onReadable($pair[0], static function (mixed $stream, mixed $w) use ($payload): void {
            $payload->called = true;
        });
        $watcher->cancel();
        unset($payload, $watcher);
        $this->assertNull($weak->get());
        $this->assertTrue($loop->isIdle());
        \fclose($pair[0]);
        \fclose($pair[1]);
    }

    #[Test]
    public function canceledSignalWatcherReleasesCallbackAndStateWithoutGc(): void
    {
        $loop = new EventLoop();
        $payload = new \stdClass();
        $weak = \WeakReference::create($payload);
        $watcher = $loop->onSignal(\SIGUSR2, static function (int $signal, mixed $w) use ($payload): void {
            $payload->called = true;
        });
        $watcher->cancel();
        unset($payload, $watcher);
        $this->assertNull($weak->get());
        $this->assertTrue($loop->isIdle());
    }

    #[Test]
    public function repeatedLoopLifecycleLeavesNoCollectableCycles(): void
    {
        \gc_collect_cycles();

        for ($i = 0; $i < 200; $i++) {
            $loop = new EventLoop();
            $loop->queue(static function (): void {
            });
            $loop->defer(static function (int $value): void {
            }, $i);
            $loop->delay(0, static function (): void {
            });
            $loop->run();
            unset($loop);
        }

        $this->assertSame(0, \gc_collect_cycles());
    }
}
