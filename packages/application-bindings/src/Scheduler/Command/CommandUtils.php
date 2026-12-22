<?php

declare(strict_types=1);

namespace Renesans\Bindings\Scheduler\Command;

use Renesans\Application\Application;
use Renesans\Console\Input;
use Renesans\Coroutine\Coroutine;
use Renesans\Scheduler\Exception\InvalidSchedulerException;
use Renesans\Scheduler\Scheduler;
use Time\Duration;

final class CommandUtils
{
    public static function scheduler(Application $app): Scheduler
    {
        $scheduler = $app->get(Scheduler::class);

        if (!$scheduler instanceof Scheduler) {
            throw new InvalidSchedulerException('Scheduler service is invalid');
        }

        return $scheduler;
    }

    public static function nullableIntOption(Input $input, string $name): ?int
    {
        $value = $input->getOption($name);

        if ($value === null || $value === '') {
            return null;
        }

        if (is_int($value)) {
            return $value;
        }

        if (!is_string($value) || preg_match('/^-?\d+$/', trim($value)) !== 1) {
            throw new InvalidSchedulerException(sprintf('Option --%s must be an integer', $name));
        }

        return (int) trim($value);
    }

    public static function nullableFloatOption(Input $input, string $name): ?float
    {
        $value = $input->getOption($name);

        if ($value === null || $value === '') {
            return null;
        }

        if (is_int($value) || is_float($value)) {
            $number = (float) $value;
        } elseif (is_string($value) && is_numeric(trim($value))) {
            $number = (float) trim($value);
        } else {
            throw new InvalidSchedulerException(sprintf('Option --%s must be a number', $name));
        }

        if (!is_finite($number)) {
            throw new InvalidSchedulerException(sprintf('Option --%s must be a finite number', $name));
        }

        return $number;
    }

    /**
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public static function runInCoroutine(Application $app, callable $callback): mixed
    {
        if (Coroutine::getCurrent() !== null) {
            return $callback();
        }

        $loop = $app->getLoop();

        if ($loop->isRunning()) {
            throw new InvalidSchedulerException('Cannot run scheduler command while the event loop is already running');
        }

        $future = Coroutine::createOn($loop, $callback)->getFuture();

        while (!$future->isSettled()) {
            $loop->runOnce(Duration::fromMilliseconds(10));
        }

        return $future->await();
    }
}
