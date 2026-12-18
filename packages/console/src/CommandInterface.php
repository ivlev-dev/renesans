<?php

declare(strict_types=1);

namespace Renesans\Console;

interface CommandInterface
{
    public function name(): string;

    public function description(): string;

    public function configure(InputDefinition $definition): void;

    public function execute(Input $input, Output $output): int;
}
