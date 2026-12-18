<?php

declare(strict_types=1);

namespace Renesans\Console\Command;

use Renesans\Console\AbstractCommand;
use Renesans\Console\Console;
use Renesans\Console\Input;
use Renesans\Console\Output;

final class ListCommand extends AbstractCommand
{
    private readonly Console $console;

    public function __construct(Console $console)
    {
        $this->console = $console;
    }

    public function name(): string
    {
        return 'list';
    }

    public function description(): string
    {
        return 'List available commands';
    }

    public function execute(Input $input, Output $output): int
    {
        $this->render($output);

        return 0;
    }

    public function render(Output $output): void
    {
        $commands = $this->console->commands();
        $width = 0;

        foreach ($commands as $name => $command) {
            $width = max($width, strlen($name));
        }

        $output->writeln('Available commands:');

        foreach ($commands as $name => $command) {
            $description = $command->description();
            $line = '  ' . str_pad($name, $width);

            if ($description !== '') {
                $line .= '  ' . $description;
            }

            $output->writeln($line);
        }
    }
}
