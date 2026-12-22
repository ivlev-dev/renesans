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

final class MigrateCommand extends AbstractCommand
{
    public function __construct(
        private readonly Application $app,
    ) {
    }

    public function name(): string
    {
        return 'migrate';
    }

    public function description(): string
    {
        return 'Run pending database migrations';
    }

    public function configure(InputDefinition $definition): void
    {
        $definition->addOption(new InputOption('dry-run', null, InputOption::VALUE_NONE, 'Show SQL without executing migrations'));
        $definition->addOption(new InputOption('limit', null, InputOption::VALUE_REQUIRED, 'Maximum number of migrations to run'));
    }

    public function execute(Input $input, Output $output): int
    {
        try {
            $dryRun = $input->getOption('dry-run') === true;
            $limit = self::parseLimit($input->getOption('limit'));
            $migrator = $this->app->get(Migrator::class);

            if (!$migrator instanceof Migrator) {
                throw new MigrationException('Migrator service is invalid');
            }

            $records = $migrator->migrate($limit, $dryRun);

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

    private static function parseLimit(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_int($value)) {
            if ($value < 0) {
                throw new MigrationException('Limit must be a non-negative integer');
            }

            return $value;
        }

        if (!is_string($value) || preg_match('/^\d+$/', trim($value)) !== 1) {
            throw new MigrationException('Limit must be a non-negative integer');
        }

        return (int) trim($value);
    }
}
