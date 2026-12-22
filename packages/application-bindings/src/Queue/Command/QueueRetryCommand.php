<?php

declare(strict_types=1);

namespace Renesans\Bindings\Queue\Command;

use Renesans\Application\Application;
use Renesans\Console\AbstractCommand;
use Renesans\Console\Input;
use Renesans\Console\InputArgument;
use Renesans\Console\InputDefinition;
use Renesans\Console\InputOption;
use Renesans\Console\Output;
use Renesans\Queue\Exception\QueueException;
use Throwable;

final class QueueRetryCommand extends AbstractCommand
{
    public function __construct(
        private readonly Application $app,
    ) {
    }

    public function name(): string
    {
        return 'queue:retry';
    }

    public function description(): string
    {
        return 'Retry a failed queue job by id or all failed jobs';
    }

    public function configure(InputDefinition $definition): void
    {
        $definition->addArgument(new InputArgument('target', 'Failed job id or "all"', true));
        $definition->addOption(new InputOption('connection', null, InputOption::VALUE_REQUIRED, 'Queue connection name'));
        $definition->addOption(new InputOption('queue', null, InputOption::VALUE_REQUIRED, 'Queue name (defaults to configured default queue)'));
    }

    public function execute(Input $input, Output $output): int
    {
        $id = null;
        $retried = 0;

        try {
            $manager = CommandUtils::manager($this->app);
            $connection = CommandUtils::connectionOption($input);
            $queue = CommandUtils::queueOption($input, $manager, $connection);
            $target = $input->getArgument('target');

            if (!is_string($target) || trim($target) === '') {
                throw new QueueException('Retry target must be a failed job id or "all"');
            }

            $target = trim($target);
            $id = strtolower($target) === 'all' ? null : $target;
            $retried = CommandUtils::runInCoroutine(
                $this->app,
                static fn (): int => $manager->retryFailed($queue, $id, $connection),
            );
        } catch (Throwable $error) {
            $output->writelnError($error->getMessage() !== '' ? $error->getMessage() : $error::class);

            return 1;
        }

        if ($id !== null && $retried === 0) {
            $output->writelnError(sprintf('Failed job "%s" was not found.', $id));

            return 1;
        }

        if ($retried === 0) {
            $output->writeln('No failed jobs to retry.');

            return 0;
        }

        $output->writeln(sprintf('Retried %d failed job(s).', $retried));

        return 0;
    }
}
