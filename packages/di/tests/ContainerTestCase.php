<?php

declare(strict_types=1);

namespace Renesans\DI\Tests;

use PHPUnit\Framework\TestCase;
use Renesans\Coroutine\Future;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\timeout;

abstract class ContainerTestCase extends TestCase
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

    protected function runInCoroutine(callable $callback, float $timeoutSeconds = 5.0): mixed
    {
        $future = timeout(async($callback), $timeoutSeconds);
        $this->loop->run();

        return $future->await();
    }

    /**
     * @param list<callable(): mixed> $callbacks
     * @return list<mixed>
     */
    protected function runConcurrently(array $callbacks, float $timeoutSeconds = 5.0): array
    {
        $futures = [];

        foreach ($callbacks as $callback) {
            $futures[] = async($callback);
        }

        $guarded = timeout(Future::all($futures), $timeoutSeconds);
        $this->loop->run();
        $result = $guarded->await();

        return is_array($result) ? array_values($result) : [];
    }
}
