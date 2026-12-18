<?php

declare(strict_types=1);

namespace Renesans\Console\Tests\Fixtures;

use Renesans\Console\AbstractCommand;
use Renesans\Console\CommandInterface;
use Renesans\Console\Input;
use Renesans\Console\InputDefinition;
use Renesans\Console\InputOption;
use Renesans\Console\Interaction;
use Renesans\Console\Output;

final class InteractiveGreetCommand extends AbstractCommand
{
    public bool $interacted = false;

    public function name(): string
    {
        return 'interactive-greet';
    }

    public function interact(Input $input, Output $output, Interaction $interaction): void
    {
        $this->interacted = true;
        $name = (string) $interaction->ask('Your name?', 'world');
        $upper = $interaction->confirm('Uppercase?', false);

        $this->name = $name;
        $this->upper = $upper;
    }

    private string $name = 'world';

    private bool $upper = false;

    public function execute(Input $input, Output $output): int
    {
        $text = 'Hello, ' . $this->name . '!';

        if ($this->upper) {
            $text = strtoupper($text);
        }

        $output->writeln($text);

        return 0;
    }
}

final class PlainCommand implements CommandInterface
{
    public function name(): string
    {
        return 'plain';
    }

    public function description(): string
    {
        return 'Plain command';
    }

    public function configure(InputDefinition $definition): void
    {
    }

    public function execute(Input $input, Output $output): int
    {
        $output->writeln('plain');

        return 0;
    }
}

final class VerbosityCommand extends AbstractCommand
{
    public function name(): string
    {
        return 'verbosity';
    }

    public function execute(Input $input, Output $output): int
    {
        $output->writeln((string) $output->getVerbosity());

        return 0;
    }
}

final class ConflictOptionCommand extends AbstractCommand
{
    public function name(): string
    {
        return 'conflict';
    }

    public function configure(InputDefinition $definition): void
    {
        $definition->addOption(new InputOption('verbose', 'v', InputOption::VALUE_REQUIRED, 'Custom verbose'));
        $definition->addOption(new InputOption('q-option', 'q', InputOption::VALUE_NONE, 'Custom q'));
    }

    public function execute(Input $input, Output $output): int
    {
        $output->writeln((string) $input->getOption('verbose'));

        return 0;
    }
}
