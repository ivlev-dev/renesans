<?php

declare(strict_types=1);

namespace Renesans\Database;

use Renesans\Coroutine\Coroutine;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Time\Duration;

final class CoroutineRunner
{
    public static function run(callable $callback, ?EventLoop $loop = null): mixed
    {
        if (Coroutine::getCurrent() !== null) {
            return $callback();
        }

        $loop ??= Loop::get();

        if ($loop->isRunning()) {
            throw new \LogicException('Event loop is already running outside a coroutine');
        }

        $future = Coroutine::createOn($loop, $callback)->getFuture();

        while (!$future->isSettled()) {
            $loop->runOnce(Duration::fromMilliseconds(10));
        }

        return $future->await();
    }
}
