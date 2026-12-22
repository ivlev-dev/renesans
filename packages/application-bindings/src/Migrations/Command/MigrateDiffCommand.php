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
use Renesans\Migrations\OrmSchemaDiffer;
use Renesans\Orm\EntityManager;
use Throwable;

final class MigrateDiffCommand extends AbstractCommand
{
    public function __construct(
        private readonly Application $app,
    ) {
    }

    public function name(): string
    {
        return 'migrate:diff';
    }

    public function description(): string
    {
        return 'Generate a migration from ORM schema differences';
    }

    public function configure(InputDefinition $definition): void
    {
        $definition->addOption(new InputOption('name', null, InputOption::VALUE_REQUIRED, 'Migration name', 'schema_diff'));
        $definition->addOption(new InputOption('dry-run', null, InputOption::VALUE_NONE, 'Show SQL without writing a migration file'));
        $definition->addOption(new InputOption('drop-extra-columns', null, InputOption::VALUE_NONE, 'Generate statements for columns missing from metadata'));
    }

    public function execute(Input $input, Output $output): int
    {
        try {
            $nameOption = $input->getOption('name');
            $name = is_string($nameOption) && trim($nameOption) !== '' ? $nameOption : 'schema_diff';
            $snakeName = CommandUtils::normalizeName($name);
            $dryRun = $input->getOption('dry-run') === true;
            $dropExtraColumns = $input->getOption('drop-extra-columns') === true;

            if (!$this->app->has(EntityManager::class)) {
                throw new MigrationException('EntityManager service is not registered in the container');
            }

            $entityManager = $this->app->get(EntityManager::class);

            if (!$entityManager instanceof EntityManager) {
                throw new MigrationException('EntityManager service is invalid');
            }

            $classes = $this->app->config('orm.classes', []);

            if (!is_array($classes) || $classes === []) {
                throw new MigrationException("Configuration 'orm.classes' must be a non-empty array of entity class names");
            }

            $normalizedClasses = [];

            foreach ($classes as $class) {
                if (!is_string($class) || trim($class) === '') {
                    throw new MigrationException("Configuration 'orm.classes' must contain non-empty strings");
                }

                $normalizedClasses[] = $class;
            }

            $differ = new OrmSchemaDiffer($entityManager, $normalizedClasses);
            $diff = $differ->diff($dropExtraColumns);
            $up = $diff['up'];
            $down = $diff['down'];
            $warnings = $diff['warnings'];

            if ($up === [] && $down === [] && $warnings === []) {
                $output->writeln('No schema changes detected.');

                return 0;
            }

            if ($dryRun) {
                if ($up === [] && $down === []) {
                    $output->writeln('No schema changes detected.');
                } else {
                    $output->writeln('Up:');

                    foreach ($up as $sql) {
                        $output->writeln('  ' . $sql);
                    }

                    $output->writeln('Down:');

                    foreach ($down as $sql) {
                        $output->writeln('  ' . $sql);
                    }
                }

                foreach ($warnings as $warning) {
                    $output->writeln('Warning: ' . $warning);
                }

                return 0;
            }

            foreach ($warnings as $warning) {
                $output->writeln('Warning: ' . $warning);
            }

            if ($up === [] && $down === []) {
                $output->writeln('No schema changes detected.');

                return 0;
            }

            $directory = CommandUtils::migrationDirectory($this->app);
            $path = CommandUtils::writeMigration(
                $directory,
                $snakeName,
                CommandUtils::renderDiffMigration($snakeName, $up, $down),
            );

            $output->writeln($path);

            return 0;
        } catch (Throwable $error) {
            $output->writelnError($error->getMessage() !== '' ? $error->getMessage() : $error::class);

            return 1;
        }
    }
}
