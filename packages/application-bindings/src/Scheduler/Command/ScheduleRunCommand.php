<?php

declare(strict_types=1);

namespace Renesans\Bindings\Scheduler\Command;

use Renesans\Application\Application;
use Renesans\Console\AbstractCommand;
use Renesans\Console\Input;
use Renesans\Console\Output;
use Throwable;

final class ScheduleRunCommand extends AbstractCommand
{
    public function __construct(
        private readonly Application $app,
    ) {
    }

    public function name(): string
    {
        return 'schedule:run';
    }

    public function description(): string
    {
        return 'Run due scheduled tasks once';
    }

    public function execute(Input $input, Output $output): int
    {
        try {
            $scheduler = CommandUtils::scheduler($this->app);
            $results = CommandUtils::runInCoroutine(
                $this->app,
                static fn () => $scheduler->runDue(),
            );
        } catch (Throwable $error) {
            $output->writelnError($error->getMessage() !== '' ? $error->getMessage() : $error::class);

            return 1;
        }

        if ($results === []) {
            $output->writeln('No due scheduled tasks.');

            return 0;
        }

        $failed = false;

        foreach ($results as $result) {
            $line = sprintf(
                '[%s] %s (%d ms)',
                $result->status->value,
                $result->taskName,
                (int) round($result->durationSeconds * 1000.0),
            );

            if ($result->error !== null) {
                $line .= ': ' . $result->error->getMessage();
            }

            if ($result->isFailed()) {
                $failed = true;
                $output->writelnError($line);
            } else {
                $output->writeln($line);
            }
        }

        return $failed ? 1 : 0;
    }
}
