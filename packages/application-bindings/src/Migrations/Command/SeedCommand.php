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
use Renesans\Migrations\Seeder\SeederRunner;
use Throwable;

class SeedCommand extends AbstractCommand
{
    public function __construct(
        private readonly Application $app,
    ) {
    }

    public function name(): string
    {
        return 'db:seed';
    }

    public function description(): string
    {
        return 'Run database seeders';
    }

    public function configure(InputDefinition $definition): void
    {
        $definition->addOption(new InputOption(
            'class',
            null,
            InputOption::VALUE_REQUIRED,
            'Seeder class name (comma-separated list is supported)',
        ));
        $definition->addOption(new InputOption('force', null, InputOption::VALUE_NONE, 'Run the command in production'));
    }

    public function execute(Input $input, Output $output): int
    {
        try {
            CommandUtils::assertForceInProduction($this->app, $input, $this->name());
            $classOption = $input->getOption('class');
            $classes = null;

            if ($classOption !== null) {
                if (!is_string($classOption) || trim($classOption) === '') {
                    throw new MigrationException('Option --class must not be empty');
                }

                $classes = [];

                foreach (explode(',', $classOption) as $entry) {
                    $class = ltrim(trim($entry), '\\');

                    if ($class === '') {
                        throw new MigrationException('Option --class must contain non-empty seeder class names');
                    }

                    $classes[] = $class;
                }
            }

            $runner = $this->app->get(SeederRunner::class);

            if (!$runner instanceof SeederRunner) {
                throw new MigrationException('SeederRunner service is invalid');
            }

            $executed = $runner->run($classes, static function (string $message) use ($output): void {
                $output->writeln($message);
            });

            if ($executed === []) {
                $output->writeln('Nothing to seed.');

                return 0;
            }

            $output->writeln(sprintf('Seeded %d seeder(s).', count($executed)));

            return 0;
        } catch (Throwable $error) {
            $output->writelnError($error->getMessage() !== '' ? $error->getMessage() : $error::class);

            return 1;
        }
    }
}
