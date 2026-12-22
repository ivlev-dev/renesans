<?php

declare(strict_types=1);

namespace Renesans\Bindings\Scheduler\Command;

use DateTimeImmutable;
use DateTimeZone;
use Renesans\Application\Application;
use Renesans\Console\AbstractCommand;
use Renesans\Console\Input;
use Renesans\Console\Output;
use Renesans\Console\Table;
use Renesans\Scheduler\Exception\InvalidCronExpressionException;
use Throwable;

final class ScheduleListCommand extends AbstractCommand
{
    public function __construct(
        private readonly Application $app,
    ) {
    }

    public function name(): string
    {
        return 'schedule:list';
    }

    public function description(): string
    {
        return 'List registered scheduled tasks and their next runs';
    }

    public function execute(Input $input, Output $output): int
    {
        try {
            $scheduler = CommandUtils::scheduler($this->app);
            $tasks = $scheduler->tasks();
        } catch (Throwable $error) {
            $output->writelnError($error->getMessage() !== '' ? $error->getMessage() : $error::class);

            return 1;
        }

        if ($tasks === []) {
            $output->writeln('No scheduled tasks.');

            return 0;
        }

        $rows = [];

        foreach ($tasks as $task) {
            try {
                $nextTimestamp = $scheduler->nextRunForTask($task);
                $next = (new DateTimeImmutable('@' . $nextTimestamp))
                    ->setTimezone(new DateTimeZone($task->timezone))
                    ->format('Y-m-d H:i:s P');
            } catch (InvalidCronExpressionException) {
                $next = 'never';
            }

            $rows[] = [
                $task->name,
                $task->expression->expression(),
                $task->timezone,
                $next,
                $task->withoutOverlapping ? 'yes' : 'no',
                (string) $task->lockTtlSeconds,
            ];
        }

        $table = new Table(
            ['Task', 'Expression', 'Timezone', 'Next run', 'Without overlapping', 'Lock TTL'],
            $rows,
        );
        $table->render($output);

        return 0;
    }
}
