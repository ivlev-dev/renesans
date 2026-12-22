<?php

declare(strict_types=1);

namespace Renesans\Bindings\Queue\Command;

use Renesans\Application\Application;
use Renesans\Console\AbstractCommand;
use Renesans\Console\Input;
use Renesans\Console\InputDefinition;
use Renesans\Console\InputOption;
use Renesans\Console\Output;
use Renesans\Queue\Exception\QueueException;
use Renesans\Queue\Worker;
use Renesans\Queue\WorkerOptions;
use Throwable;

final class QueueWorkCommand extends AbstractCommand
{
    public function __construct(
        private readonly Application $app,
    ) {
    }

    public function name(): string
    {
        return 'queue:work';
    }

    public function description(): string
    {
        return 'Process jobs from a queue with graceful SIGTERM/SIGINT shutdown';
    }

    public function configure(InputDefinition $definition): void
    {
        $definition->addOption(new InputOption('connection', null, InputOption::VALUE_REQUIRED, 'Queue connection name'));
        $definition->addOption(new InputOption('queue', null, InputOption::VALUE_REQUIRED, 'Queue name (defaults to configured default queue)'));
        $definition->addOption(new InputOption('once', null, InputOption::VALUE_NONE, 'Process at most one job and exit'));
        $definition->addOption(new InputOption('stop-when-empty', null, InputOption::VALUE_NONE, 'Stop when the queue is empty'));
        $definition->addOption(new InputOption('max-jobs', null, InputOption::VALUE_REQUIRED, 'Stop after processing this many jobs (0 = unlimited)'));
        $definition->addOption(new InputOption('max-time', null, InputOption::VALUE_REQUIRED, 'Stop after this many seconds'));
        $definition->addOption(new InputOption('max-memory', null, InputOption::VALUE_REQUIRED, 'Stop when memory usage reaches this many megabytes'));
        $definition->addOption(new InputOption('sleep', null, InputOption::VALUE_REQUIRED, 'Sleep seconds between empty polls'));
    }

    public function execute(Input $input, Output $output): int
    {
        $signals = null;

        try {
            $manager = CommandUtils::manager($this->app);
            $connection = CommandUtils::connectionOption($input);
            $queue = CommandUtils::queueOption($input, $manager, $connection);
            $base = $this->baseWorkerOptions();

            $once = $input->getOption('once') === true;
            $stopWhenEmpty = $input->getOption('stop-when-empty') === true;
            $maxJobs = CommandUtils::nullableIntOption($input, 'max-jobs');
            $maxTime = CommandUtils::nullableFloatOption($input, 'max-time');
            $maxMemoryMb = CommandUtils::nullableIntOption($input, 'max-memory');
            $sleep = CommandUtils::nullableFloatOption($input, 'sleep');

            if ($maxJobs !== null && $maxJobs < 0) {
                throw new QueueException('Option --max-jobs must not be negative');
            }

            if ($maxTime !== null && $maxTime < 0.0) {
                throw new QueueException('Option --max-time must not be negative');
            }

            if ($sleep !== null && $sleep < 0.0) {
                throw new QueueException('Option --sleep must not be negative');
            }

            $memoryLimitBytes = $base->memoryLimitBytes;

            if ($maxMemoryMb !== null) {
                if ($maxMemoryMb < 1) {
                    throw new QueueException('Option --max-memory must be a positive number of megabytes');
                }

                if ($maxMemoryMb > intdiv(PHP_INT_MAX, 1024 * 1024)) {
                    throw new QueueException('Option --max-memory is too large');
                }

                $memoryLimitBytes = $maxMemoryMb * 1024 * 1024;
            }

            $workerOptions = new WorkerOptions(
                maxJobs: $once ? 1 : ($maxJobs ?? $base->maxJobs),
                maxTime: $maxTime ?? $base->maxTime,
                memoryLimitBytes: $memoryLimitBytes,
                sleepSeconds: $sleep ?? $base->sleepSeconds,
                visibilityTimeout: $base->visibilityTimeout,
                stopWhenEmpty: $once || $stopWhenEmpty || $base->stopWhenEmpty,
            );
            $worker = $manager->worker($connection, $workerOptions);
            $signals = self::installSignalHandlers($worker);

            $handled = CommandUtils::runInCoroutine(
                $this->app,
                static fn (): int => $worker->run($queue),
            );

            $output->writeln(sprintf(
                'Processed %d job(s) (stop reason: %s).',
                $handled,
                $worker->getStopReason() ?? 'unknown',
            ));

            return 0;
        } catch (Throwable $error) {
            $output->writelnError($error->getMessage() !== '' ? $error->getMessage() : $error::class);

            return 1;
        } finally {
            if ($signals !== null) {
                self::restoreSignalHandlers($signals);
            }
        }
    }

    private function baseWorkerOptions(): WorkerOptions
    {
        $container = $this->app->getContainer();

        if (!$container->isRegistered(WorkerOptions::class)) {
            return new WorkerOptions();
        }

        $options = $this->app->get(WorkerOptions::class);

        if (!$options instanceof WorkerOptions) {
            throw new QueueException('WorkerOptions service is invalid');
        }

        return $options;
    }

    /**
     * @return array{async: ?bool, handlers: array<int, callable|int>}|null
     */
    private static function installSignalHandlers(Worker $worker): ?array
    {
        if (
            !function_exists('pcntl_signal')
            || !function_exists('pcntl_async_signals')
            || !function_exists('pcntl_signal_get_handler')
            || !defined('SIGTERM')
            || !defined('SIGINT')
        ) {
            return null;
        }

        $previousAsync = pcntl_async_signals(true);
        $handlers = [];

        foreach ([SIGTERM, SIGINT] as $signal) {
            $handlers[$signal] = pcntl_signal_get_handler($signal);
            pcntl_signal($signal, static function () use ($worker): void {
                $worker->requestStop();
            });
        }

        return ['async' => $previousAsync, 'handlers' => $handlers];
    }

    /**
     * @param array{async: ?bool, handlers: array<int, callable|int>} $signals
     */
    private static function restoreSignalHandlers(array $signals): void
    {
        foreach ($signals['handlers'] as $signal => $handler) {
            pcntl_signal($signal, $handler);
        }

        if ($signals['async'] !== null) {
            pcntl_async_signals($signals['async']);
        }
    }
}
