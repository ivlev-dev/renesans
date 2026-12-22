<?php

declare(strict_types=1);

namespace Renesans\Bindings\Migrations\Command;

use Renesans\Application\Application;
use Renesans\Console\AbstractCommand;
use Renesans\Console\Input;
use Renesans\Console\Output;
use Renesans\Migrations\Exception\MigrationException;
use Renesans\Migrations\Migrator;
use Throwable;

final class MigrateStatusCommand extends AbstractCommand
{
    public function __construct(
        private readonly Application $app,
    ) {
    }

    public function name(): string
    {
        return 'migrate:status';
    }

    public function description(): string
    {
        return 'Show the status of database migrations';
    }

    public function execute(Input $input, Output $output): int
    {
        try {
            $migrator = $this->app->get(Migrator::class);

            if (!$migrator instanceof Migrator) {
                throw new MigrationException('Migrator service is invalid');
            }

            $records = $migrator->status();

            if ($records === []) {
                $output->writeln('No migrations found.');

                return 0;
            }

            foreach ($records as $record) {
                $line = sprintf('[%s] %s %s', $record['status'], $record['version'], $record['name']);

                if ($record['batch'] !== null) {
                    $line .= sprintf(' [batch=%d]', $record['batch']);
                }

                $output->writeln($line);
            }

            return 0;
        } catch (Throwable $error) {
            $output->writelnError($error->getMessage() !== '' ? $error->getMessage() : $error::class);

            return 1;
        }
    }
}
