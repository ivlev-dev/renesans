<?php

declare(strict_types=1);

namespace Renesans\Bindings\Migrations\Command;

use Renesans\Application\Application;
use Renesans\Console\AbstractCommand;
use Renesans\Console\Input;
use Renesans\Console\Output;
use Renesans\Migrations\Exception\MigrationException;
use Renesans\Migrations\MigrationRepository;
use Renesans\Migrations\Migrator;
use Throwable;

final class MigrateInstallCommand extends AbstractCommand
{
    public function __construct(
        private readonly Application $app,
    ) {
    }

    public function name(): string
    {
        return 'migrate:install';
    }

    public function description(): string
    {
        return 'Create the migration journal table';
    }

    public function execute(Input $input, Output $output): int
    {
        try {
            $migrator = $this->app->get(Migrator::class);

            if ($migrator instanceof Migrator) {
                $migrator->install();
                $table = $migrator->getRepository()->table();
            } else {
                $repository = $this->app->get(MigrationRepository::class);

                if (!$repository instanceof MigrationRepository) {
                    throw new MigrationException('MigrationRepository service is invalid');
                }

                $repository->ensureTable();
                $table = $repository->table();
            }

            $output->writeln(sprintf("Migration table '%s' is ready.", $table));

            return 0;
        } catch (Throwable $error) {
            $output->writelnError($error->getMessage() !== '' ? $error->getMessage() : $error::class);

            return 1;
        }
    }
}
