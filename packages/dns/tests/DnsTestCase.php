<?php

declare(strict_types=1);

namespace Renesans\Dns\Tests;

use PHPUnit\Framework\TestCase;
use Renesans\Coroutine\Future;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Time\Duration;

use function Renesans\Coroutine\await;

require_once __DIR__ . '/Support/LocalUdpDnsServer.php';
require_once __DIR__ . '/Support/LocalTcpDnsServer.php';

abstract class DnsTestCase extends TestCase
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

    protected function driveUntil(callable $condition, float $timeoutSeconds = 5.0): void
    {
        $deadline = \hrtime(true) + (int) ($timeoutSeconds * 1_000_000_000);

        while (!$condition()) {
            $now = \hrtime(true);

            if ($now >= $deadline) {
                $this->fail('Event loop condition was not satisfied in time');
            }

            $remaining = (int) \min(20_000_000, $deadline - $now);
            $this->loop->runOnce(Duration::fromNanoseconds(\max(1, $remaining)));
        }
    }

    /**
     * @template T
     * @param Future<T> $future
     * @return T
     */
    protected function resolveFuture(Future $future, float $timeoutSeconds = 5.0): mixed
    {
        $this->driveUntil(static fn (): bool => !$future->isPending(), $timeoutSeconds);

        return await($future);
    }

    protected function assertLoopIdle(): void
    {
        $this->assertTrue($this->loop->isIdle(), 'Event loop is expected to be idle');
    }
}
