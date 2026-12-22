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

final class MigrateRollbackCommand extends AbstractCommand
{
    public function __construct(
        private readonly Application $app,
    ) {
    }

    public function name(): string
    {
        return 'migrate:rollback';
    }

    public function description(): string
    {
        return 'Rollback the last database migration batch or a number of migrations';
    }

    public function configure(InputDefinition $definition): void
    {
        $definition->addOption(new InputOption('steps', null, InputOption::VALUE_REQUIRED, 'Number of migrations to rollback'));
        $definition->addOption(new InputOption('dry-run', null, InputOption::VALUE_NONE, 'Show SQL without executing rollback'));
    }

    public function execute(Input $input, Output $output): int
    {
        try {
            $dryRun = $input->getOption('dry-run') === true;
            $steps = self::parseSteps($input->getOption('steps'));
            $migrator = $this->app->get(Migrator::class);

            if (!$migrator instanceof Migrator) {
                throw new MigrationException('Migrator service is invalid');
            }

            $records = $migrator->rollback($steps, $dryRun);

            if ($records === []) {
                $output->writeln('Nothing to rollback.');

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

                if ($record['status'] === 'dry-run') {
                    foreach ($record['sql'] ?? [] as $sql) {
                        $output->writeln('  ' . $sql);
                    }
                }
            }

            return 0;
        } catch (Throwable $error) {
            $output->writelnError($error->getMessage() !== '' ? $error->getMessage() : $error::class);

            return 1;
        }
    }

    private static function parseSteps(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_int($value)) {
            if ($value < 0) {
                throw new MigrationException('Steps must be a non-negative integer');
            }

            return $value;
        }

        if (!is_string($value) || preg_match('/^\d+$/', trim($value)) !== 1) {
            throw new MigrationException('Steps must be a non-negative integer');
        }

        return (int) trim($value);
    }
}
