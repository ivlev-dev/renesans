<?php

declare(strict_types=1);

namespace Renesans\Coroutine\Tests;

use PHPUnit\Framework\TestCase;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Time\Duration;

abstract class CoroutineTestCase extends TestCase
{
    protected EventLoop $loop;

    protected function setUp(): void
    {
        $this->loop = new EventLoop();
        Loop::set($this->loop);
    }

    protected function tearDown(): void
    {
        Loop::reset();
    }

    protected function runLoop(float $timeoutSeconds = 0.8): void
    {
        $deadline = \hrtime(true) + (int) ($timeoutSeconds * 1_000_000_000);

        while (!$this->loop->isIdle()) {
            $now = \hrtime(true);

            if ($now >= $deadline) {
                $this->fail('Event loop did not become idle in time');
            }

            $remaining = \min(20_000_000, $deadline - $now);
            $this->loop->runOnce(Duration::fromNanoseconds(\max(1, $remaining)));
        }
    }

    protected function assertLoopIdle(): void
    {
        $this->assertTrue($this->loop->isIdle());
    }
}
