<?php

declare(strict_types=1);

namespace Renesans\Features\Tests\Support;

use PHPUnit\Framework\TestCase;
use Renesans\Coroutine\Future;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Time\Duration;

use function Renesans\Coroutine\async;

abstract class RuntimeTestCase extends TestCase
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

    protected function runCoroutine(callable $callback, float $timeoutSeconds = 5.0): mixed
    {
        /** @var Future<mixed> $future */
        $future = async($callback);
        $deadline = hrtime(true) + (int) ($timeoutSeconds * 1_000_000_000);

        while (!$future->isSettled() || !$this->loop->isIdle()) {
            $now = hrtime(true);

            if ($now >= $deadline) {
                $this->fail('Coroutine did not finish in time');
            }

            $remaining = min(20_000_000, $deadline - $now);
            $this->loop->runOnce(Duration::fromNanoseconds(max(1, $remaining)));
        }

        return $future->await();
    }
}
