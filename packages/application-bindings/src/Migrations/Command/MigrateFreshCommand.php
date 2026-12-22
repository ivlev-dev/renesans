<?php

declare(strict_types=1);

namespace Renesans\Bindings\Migrations\Command;

use Renesans\Application\Application;
use Renesans\Console\AbstractCommand;
use Renesans\Console\Input;
use Renesans\Console\InputDefinition;
use Renesans\Console\InputOption;
use Renesans\Console\Output;
use Renesans\Migrations\Exception\MigrationException;
use Renesans\Migrations\Migrator;
use Throwable;

final class MigrateFreshCommand extends AbstractCommand
{
    public function __construct(
        private readonly Application $app,
    ) {
    }

    public function name(): string
    {
        return 'migrate:fresh';
    }

    public function description(): string
    {
        return 'Drop all tables and run all database migrations';
    }

    public function configure(InputDefinition $definition): void
    {
        $definition->addOption(new InputOption('force', null, InputOption::VALUE_NONE, 'Run the command in production'));
    }

    public function execute(Input $input, Output $output): int
    {
        try {
            CommandUtils::assertForceInProduction($this->app, $input, $this->name());
            $migrator = $this->app->get(Migrator::class);

            if (!$migrator instanceof Migrator) {
                throw new MigrationException('Migrator service is invalid');
            }

            $records = $migrator->fresh();
            $output->writeln('Dropped all tables.');

            if ($records === []) {
                $output->writeln('Nothing to migrate.');

                return 0;
            }

            foreach ($records as $record) {
                $output->writeln(sprintf(
                    '[%s] %s %s (%d ms)',
                    $record['status'],
                    $record['version'],
                    $record['name'],
                    $record['executionMs'],
                ));
            }

            return 0;
        } catch (Throwable $error) {
            $output->writelnError($error->getMessage() !== '' ? $error->getMessage() : $error::class);

            return 1;
        }
    }
}
