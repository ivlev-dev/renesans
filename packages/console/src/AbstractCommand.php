<?php

declare(strict_types=1);

namespace Renesans\Console;

abstract class AbstractCommand implements CommandInterface, InteractiveCommandInterface
{
    public function description(): string
    {
        return '';
    }

    public function configure(InputDefinition $definition): void
    {
    }

    public function interact(Input $input, Output $output, Interaction $interaction): void
    {
    }

    abstract public function execute(Input $input, Output $output): int;
}
