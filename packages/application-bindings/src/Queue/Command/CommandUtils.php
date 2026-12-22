<?php

declare(strict_types=1);

namespace Renesans\Bindings\Queue\Command;

use Renesans\Application\Application;
use Renesans\Console\Input;
use Renesans\Database\CoroutineRunner;
use Renesans\Queue\Exception\QueueException;
use Renesans\Queue\QueueManager;

final class CommandUtils
{
    public static function manager(Application $app): QueueManager
    {
        $manager = $app->get(QueueManager::class);

        if (!$manager instanceof QueueManager) {
            throw new QueueException('QueueManager service is invalid');
        }

        return $manager;
    }

    public static function connectionOption(Input $input): ?string
    {
        $value = $input->getOption('connection');

        if ($value === null) {
            return null;
        }

        if (!is_string($value)) {
            throw new QueueException('Option --connection must be a non-empty string');
        }

        $trimmed = trim($value);

        if ($trimmed === '') {
            throw new QueueException('Option --connection must be a non-empty string');
        }

        return $trimmed;
    }

    public static function queueOption(Input $input, QueueManager $manager, ?string $connection): string
    {
        $value = $input->getOption('queue');

        if ($value === null) {
            return $manager->queue($connection)->options()->defaultQueue;
        }

        if (!is_string($value) || trim($value) === '') {
            throw new QueueException('Option --queue must be a non-empty string');
        }

        return trim($value);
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
            throw new QueueException(sprintf('Option --%s must be an integer', $name));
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
            throw new QueueException(sprintf('Option --%s must be a number', $name));
        }

        if (!is_finite($number)) {
            throw new QueueException(sprintf('Option --%s must be a finite number', $name));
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
        return CoroutineRunner::run($callback, $app->getLoop());
    }
}
