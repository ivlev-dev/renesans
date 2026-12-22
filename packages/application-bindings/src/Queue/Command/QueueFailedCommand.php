<?php

declare(strict_types=1);

namespace Renesans\Bindings\Queue\Command;

use Renesans\Application\Application;
use Renesans\Console\AbstractCommand;
use Renesans\Console\Input;
use Renesans\Console\InputDefinition;
use Renesans\Console\InputOption;
use Renesans\Console\Output;
use Renesans\Console\Table;
use Renesans\Queue\Exception\QueueException;
use Throwable;

final class QueueFailedCommand extends AbstractCommand
{
    public function __construct(
        private readonly Application $app,
    ) {
    }

    public function name(): string
    {
        return 'queue:failed';
    }

    public function description(): string
    {
        return 'List failed (dead-letter) queue jobs';
    }

    public function configure(InputDefinition $definition): void
    {
        $definition->addOption(new InputOption('connection', null, InputOption::VALUE_REQUIRED, 'Queue connection name'));
        $definition->addOption(new InputOption('queue', null, InputOption::VALUE_REQUIRED, 'Queue name (defaults to configured default queue)'));
        $definition->addOption(new InputOption('limit', null, InputOption::VALUE_REQUIRED, 'Maximum number of failed jobs to show'));
    }

    public function execute(Input $input, Output $output): int
    {
        try {
            $manager = CommandUtils::manager($this->app);
            $connection = CommandUtils::connectionOption($input);
            $queue = CommandUtils::queueOption($input, $manager, $connection);
            $limit = CommandUtils::nullableIntOption($input, 'limit');

            if ($limit !== null && $limit < 0) {
                throw new QueueException('Option --limit must not be negative');
            }

            $failed = CommandUtils::runInCoroutine(
                $this->app,
                static fn (): array => $manager->failedJobs($queue, $limit, $connection),
            );
        } catch (Throwable $error) {
            $output->writelnError($error->getMessage() !== '' ? $error->getMessage() : $error::class);

            return 1;
        }

        if ($failed === []) {
            $output->writeln('No failed jobs.');

            return 0;
        }

        $rows = [];

        foreach ($failed as $job) {
            $exception = trim(sprintf(
                '%s%s',
                $job->exceptionClass ?? '',
                $job->exceptionMessage !== null && $job->exceptionMessage !== ''
                    ? ': ' . $job->exceptionMessage
                    : '',
            ));
            $rows[] = [
                $job->id,
                $job->queue,
                $job->jobClass,
                sprintf('%d/%d', $job->attempts, $job->maxAttempts),
                $job->failedAt > 0 ? gmdate('Y-m-d H:i:s', $job->failedAt) : '-',
                $exception !== '' ? $exception : '-',
            ];
        }

        $table = new Table(['ID', 'Queue', 'Job', 'Attempts', 'Failed at (UTC)', 'Exception'], $rows);
        $table->render($output);

        return 0;
    }
}
