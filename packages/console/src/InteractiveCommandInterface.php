<?php

declare(strict_types=1);

namespace Renesans\Console;

interface InteractiveCommandInterface
{
    public function interact(Input $input, Output $output, Interaction $interaction): void;
}
