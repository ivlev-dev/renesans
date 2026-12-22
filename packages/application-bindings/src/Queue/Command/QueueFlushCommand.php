<?php

declare(strict_types=1);

namespace Renesans\Bindings\Queue\Command;

use Renesans\Application\Application;
use Renesans\Console\AbstractCommand;
use Renesans\Console\Input;
use Renesans\Console\InputDefinition;
use Renesans\Console\InputOption;
use Renesans\Console\Output;
use Throwable;

final class QueueFlushCommand extends AbstractCommand
{
    public function __construct(
        private readonly Application $app,
    ) {
    }

    public function name(): string
    {
        return 'queue:flush';
    }

    public function description(): string
    {
        return 'Remove all failed (dead-letter) jobs from a queue';
    }

    public function configure(InputDefinition $definition): void
    {
        $definition->addOption(new InputOption('connection', null, InputOption::VALUE_REQUIRED, 'Queue connection name'));
        $definition->addOption(new InputOption('queue', null, InputOption::VALUE_REQUIRED, 'Queue name (defaults to configured default queue)'));
    }

    public function execute(Input $input, Output $output): int
    {
        try {
            $manager = CommandUtils::manager($this->app);
            $connection = CommandUtils::connectionOption($input);
            $queue = CommandUtils::queueOption($input, $manager, $connection);
            $removed = CommandUtils::runInCoroutine(
                $this->app,
                static fn (): int => $manager->purgeFailed($queue, $connection),
            );
        } catch (Throwable $error) {
            $output->writelnError($error->getMessage() !== '' ? $error->getMessage() : $error::class);

            return 1;
        }

        $output->writeln(sprintf('Removed %d failed job(s).', $removed));

        return 0;
    }
}
