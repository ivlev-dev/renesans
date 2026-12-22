<?php

declare(strict_types=1);

namespace Renesans\Database\Tests;

require_once __DIR__ . '/Fixtures/FakeConnection.php';
require_once __DIR__ . '/Fixtures/FakeDriver.php';

use PHPUnit\Framework\TestCase;
use Renesans\Coroutine\Future;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Time\Duration;

use function Renesans\Coroutine\async;

abstract class DatabaseTestCase extends TestCase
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

    /**
     * @param Future<mixed> $future
     */
    protected function awaitFuture(Future $future, float $timeout = 5.0): mixed
    {
        $deadline = hrtime(true) + (int) ($timeout * 1_000_000_000);

        while (!$future->isSettled()) {
            $now = hrtime(true);

            if ($now >= $deadline) {
                $this->fail('Future was not settled in time');
            }

            $remaining = min(10_000_000, $deadline - $now);
            $this->loop->runOnce(Duration::fromNanoseconds(max(1, $remaining)));
        }

        return $future->await();
    }

    /**
     * @param Future<mixed> $future
     */
    protected function awaitFutureWithProbe(Future $future, callable $probe, float $timeout = 5.0): mixed
    {
        $deadline = hrtime(true) + (int) ($timeout * 1_000_000_000);

        while (!$future->isSettled()) {
            $now = hrtime(true);

            if ($now >= $deadline) {
                $this->fail('Future was not settled in time');
            }

            $probe();
            $remaining = min(10_000_000, $deadline - $now);
            $this->loop->runOnce(Duration::fromNanoseconds(max(1, $remaining)));
        }

        return $future->await();
    }

    protected function runInCoroutine(callable $callback, float $timeout = 5.0): mixed
    {
        return $this->awaitFuture(async($callback), $timeout);
    }
}
