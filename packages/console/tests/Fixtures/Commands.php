<?php

declare(strict_types=1);

namespace Renesans\Console\Tests\Fixtures;

use Renesans\Console\AbstractCommand;
use Renesans\Console\Exception\InvalidInputException;
use Renesans\Console\Input;
use Renesans\Console\InputArgument;
use Renesans\Console\InputDefinition;
use Renesans\Console\InputOption;
use Renesans\Console\Output;
use RuntimeException;

final class GreetCommand extends AbstractCommand
{
    public function name(): string
    {
        return 'greet';
    }

    public function description(): string
    {
        return 'Greet someone';
    }

    public function configure(InputDefinition $definition): void
    {
        $definition->addArgument(new InputArgument('name', 'Person to greet', false, 'world'));
        $definition->addOption(new InputOption('uppercase', 'u', InputOption::VALUE_NONE, 'Uppercase output'));
        $definition->addOption(new InputOption('times', 't', InputOption::VALUE_REQUIRED, 'Repeat count', 1));
        $definition->addOption(
            new InputOption('tag', 'T', InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Tag to attach'),
        );
    }

    public function execute(Input $input, Output $output): int
    {
        $name = (string) $input->getArgument('name');
        $text = 'Hello, ' . $name . '!';

        if ($input->getOption('uppercase') === true) {
            $text = strtoupper($text);
        }

        $tags = $input->getOption('tag');

        if (is_array($tags) && $tags !== []) {
            $text .= ' [' . implode(',', array_map(static fn (mixed $tag): string => (string) $tag, $tags)) . ']';
        }

        $times = (int) $input->getOption('times');

        if ($times < 1) {
            $times = 1;
        }

        for ($i = 0; $i < $times; $i++) {
            $output->writeln($text);
        }

        return 0;
    }
}

final class CodeCommand extends AbstractCommand
{
    public function name(): string
    {
        return 'code';
    }

    public function description(): string
    {
        return 'Return a code';
    }

    public function configure(InputDefinition $definition): void
    {
        $definition->addArgument(new InputArgument('code', 'Exit code to return', false, '0'));
    }

    public function execute(Input $input, Output $output): int
    {
        return (int) $input->getArgument('code');
    }
}

final class FailCommand extends AbstractCommand
{
    public function name(): string
    {
        return 'fail';
    }

    public function description(): string
    {
        return 'Throws an exception';
    }

    public function execute(Input $input, Output $output): int
    {
        throw new RuntimeException('boom');
    }
}

final class InputErrorCommand extends AbstractCommand
{
    public function name(): string
    {
        return 'input-error';
    }

    public function description(): string
    {
        return 'Throws an invalid input exception';
    }

    public function execute(Input $input, Output $output): int
    {
        throw new InvalidInputException('bad input');
    }
}

final class EmptyNameCommand extends AbstractCommand
{
    public function name(): string
    {
        return '';
    }

    public function execute(Input $input, Output $output): int
    {
        return 0;
    }
}

final class NotACommand
{
}

final class Dependency
{
    public function value(): string
    {
        return 'injected value';
    }
}

final class ServiceCommand extends AbstractCommand
{
    private readonly Dependency $dependency;

    public function __construct(Dependency $dependency)
    {
        $this->dependency = $dependency;
    }

    public function name(): string
    {
        return 'service';
    }

    public function description(): string
    {
        return 'Uses a dependency';
    }

    public function execute(Input $input, Output $output): int
    {
        $output->writeln($this->dependency->value());

        return 0;
    }
}
