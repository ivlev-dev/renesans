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

final class MakeSeederCommand extends AbstractCommand
{
    public function __construct(
        private readonly Application $app,
    ) {
    }

    public function name(): string
    {
        return 'make:seeder';
    }

    public function description(): string
    {
        return 'Create a new database seeder class';
    }

    public function configure(InputDefinition $definition): void
    {
        $definition->addArgument(new InputArgument('name', 'Seeder class name', true));
        $definition->addOption(new InputOption('path', null, InputOption::VALUE_REQUIRED, 'Directory to write the seeder to'));
        $definition->addOption(new InputOption('force', null, InputOption::VALUE_NONE, 'Overwrite an existing seeder file'));
    }

    public function execute(Input $input, Output $output): int
    {
        try {
            $name = (string) $input->getArgument('name');
            $parsed = CommandUtils::parseSeederName($name);
            $pathOption = $input->getOption('path');
            $override = is_string($pathOption) && trim($pathOption) !== '' ? $pathOption : null;
            $directory = CommandUtils::seederDirectory($this->app, $override);
            $path = CommandUtils::writeSeeder(
                $directory,
                $parsed['class'],
                CommandUtils::renderSeeder($parsed['namespace'], $parsed['class']),
                $input->getOption('force') === true,
            );

            $output->writeln($path);

            return 0;
        } catch (Throwable $error) {
            $output->writelnError($error->getMessage() !== '' ? $error->getMessage() : $error::class);

            return 1;
        }
    }
}
