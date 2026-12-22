<?php

declare(strict_types=1);

namespace Renesans\Bindings\Scheduler\Command;

use Renesans\Application\Application;
use Renesans\Console\AbstractCommand;
use Renesans\Console\Input;
use Renesans\Console\InputDefinition;
use Renesans\Console\InputOption;
use Renesans\Console\Output;
use Renesans\Scheduler\Exception\InvalidSchedulerException;
use Renesans\Scheduler\SchedulerOptions;
use Throwable;

final class ScheduleWorkCommand extends AbstractCommand
{
    public function __construct(
        private readonly Application $app,
    ) {
    }

    public function name(): string
    {
        return 'schedule:work';
    }

    public function description(): string
    {
        return 'Run the scheduler daemon, sleeping until the next due task';
    }

    public function configure(InputDefinition $definition): void
    {
        $definition->addOption(new InputOption('max-iterations', null, InputOption::VALUE_REQUIRED, 'Stop after this many scheduler ticks'));
        $definition->addOption(new InputOption('max-runtime', null, InputOption::VALUE_REQUIRED, 'Stop after this many seconds'));
        $definition->addOption(new InputOption('no-immediate', null, InputOption::VALUE_NONE, 'Wait for the next due minute instead of running due tasks immediately'));
    }

    public function execute(Input $input, Output $output): int
    {
        try {
            $scheduler = CommandUtils::scheduler($this->app);
            $maxIterations = CommandUtils::nullableIntOption($input, 'max-iterations');
            $maxRuntime = CommandUtils::nullableFloatOption($input, 'max-runtime');

            if ($maxIterations !== null && $maxIterations < 1) {
                throw new InvalidSchedulerException('Option --max-iterations must be at least 1');
            }

            if ($maxRuntime !== null && $maxRuntime <= 0.0) {
                throw new InvalidSchedulerException('Option --max-runtime must be a positive number');
            }

            $options = new SchedulerOptions(
                tickIntervalSeconds: 1.0,
                maxIterations: $maxIterations,
                maxRuntimeSeconds: $maxRuntime,
                runImmediately: $input->getOption('no-immediate') !== true,
            );

            $scheduler->work($options);
        } catch (Throwable $error) {
            $output->writelnError($error->getMessage() !== '' ? $error->getMessage() : $error::class);

            return 1;
        }

        $output->writeln('Scheduler worker stopped.');

        return 0;
    }
}
