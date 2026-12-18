<?php

declare(strict_types=1);

namespace App\Command;

use Renesans\Application\Application;
use Renesans\Console\AbstractCommand;
use Renesans\Console\Input;
use Renesans\Console\InputArgument;
use Renesans\Console\InputDefinition;
use Renesans\Console\Output;

final class HelloCommand extends AbstractCommand
{
    public function __construct(
        private readonly Application $app,
    ) {
    }

    public function name(): string
    {
        return 'app:hello';
    }

    public function description(): string
    {
        return 'Print a greeting from the skeleton application';
    }

    public function configure(InputDefinition $definition): void
    {
        $definition->addArgument(
            new InputArgument('name', 'Name to greet', false, 'world'),
        );
    }

    public function execute(Input $input, Output $output): int
    {
        $name = $input->getArgument('name');
        $name = is_string($name) && $name !== '' ? $name : 'world';
        $appName = $this->app->config('app.name', 'Renesans');
        $appName = is_string($appName) ? $appName : 'Renesans';

        $output->writeln(sprintf('Hello, %s! Application: %s.', $name, $appName));

        return 0;
    }
}
