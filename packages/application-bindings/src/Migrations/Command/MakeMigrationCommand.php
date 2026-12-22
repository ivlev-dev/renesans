<?php

declare(strict_types=1);

namespace Renesans\Bindings\Migrations\Command;

use Renesans\Application\Application;
use Renesans\Console\AbstractCommand;
use Renesans\Console\Input;
use Renesans\Console\InputArgument;
use Renesans\Console\InputDefinition;
use Renesans\Console\InputOption;
use Renesans\Console\Output;
use Throwable;

final class MakeMigrationCommand extends AbstractCommand
{
    public function __construct(
        private readonly Application $app,
    ) {
    }

    public function name(): string
    {
        return 'make:migration';
    }

    public function description(): string
    {
        return 'Create a new database migration file';
    }

    public function configure(InputDefinition $definition): void
    {
        $definition->addArgument(new InputArgument('name', 'Migration name', true));
        $definition->addOption(new InputOption('path', null, InputOption::VALUE_REQUIRED, 'Directory to write the migration to'));
    }

    public function execute(Input $input, Output $output): int
    {
        try {
            $name = (string) $input->getArgument('name');
            $snakeName = CommandUtils::normalizeName($name);
            $pathOption = $input->getOption('path');
            $override = is_string($pathOption) && $pathOption !== '' ? $pathOption : null;
            $directory = CommandUtils::migrationDirectory($this->app, $override);
            $path = CommandUtils::writeMigration(
                $directory,
                $snakeName,
                CommandUtils::renderCreateMigration($snakeName),
            );

            $output->writeln($path);

            return 0;
        } catch (Throwable $error) {
            $output->writelnError($error->getMessage() !== '' ? $error->getMessage() : $error::class);

            return 1;
        }
    }
}
