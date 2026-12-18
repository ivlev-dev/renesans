<?php

declare(strict_types=1);

namespace Renesans\Console\Command;

use Renesans\Console\AbstractCommand;
use Renesans\Console\CommandInterface;
use Renesans\Console\Console;
use Renesans\Console\Exception\CommandNotFoundException;
use Renesans\Console\Input;
use Renesans\Console\InputArgument;
use Renesans\Console\InputDefinition;
use Renesans\Console\InputOption;
use Renesans\Console\Output;

final class HelpCommand extends AbstractCommand
{
    private readonly Console $console;

    public function __construct(Console $console)
    {
        $this->console = $console;
    }

    public function name(): string
    {
        return 'help';
    }

    public function description(): string
    {
        return 'Display help for a command';
    }

    public function configure(InputDefinition $definition): void
    {
        $definition->addArgument(
            new InputArgument('command', 'The command name', false, null),
        );
    }

    public function execute(Input $input, Output $output): int
    {
        $name = $input->getArgument('command');

        if (!is_string($name) || $name === '') {
            $list = $this->console->get('list');

            if ($list instanceof ListCommand) {
                $list->render($output);
            }

            $output->writeln('');
            $output->writeln('Run "help <command>" for more information about a command.');

            return 0;
        }

        if (!$this->console->has($name)) {
            throw new CommandNotFoundException(sprintf('Command "%s" is not defined.', $name));
        }

        $this->renderCommand($this->console->get($name), $output);

        return 0;
    }

    public function renderCommand(CommandInterface $command, Output $output): void
    {
        $definition = $this->console->buildDefinition($command);

        $output->writeln($command->name());
        $description = $command->description();

        if ($description !== '') {
            $output->writeln('');
            $output->writeln($description);
        }

        $output->writeln('');
        $output->writeln('Usage:');
        $output->writeln('  ' . $command->name() . ' [options] [arguments]');

        $arguments = $definition->getArguments();

        if ($arguments !== []) {
            $output->writeln('');
            $output->writeln('Arguments:');

            foreach ($arguments as $argument) {
                $parts = [
                    $argument->getName(),
                    $argument->isRequired() ? 'required' : 'optional',
                ];

                if ($argument->isArray()) {
                    $parts[] = 'array';
                }

                $parts[] = 'default=' . self::formatValue($argument->getDefault());
                $argumentDescription = $argument->getDescription();

                if ($argumentDescription !== '') {
                    $parts[] = $argumentDescription;
                }

                $output->writeln('  ' . implode('  ', $parts));
            }
        }

        $output->writeln('');
        $output->writeln('Options:');

        foreach ($definition->getOptions() as $option) {
            $parts = [self::optionLabel($option)];
            $parts[] = self::valueMode($option);
            $parts[] = 'default=' . self::formatValue($option->getDefault());
            $optionDescription = $option->getDescription();

            if ($optionDescription !== '') {
                $parts[] = $optionDescription;
            }

            $output->writeln('  ' . implode('  ', $parts));
        }
    }

    private static function optionLabel(InputOption $option): string
    {
        $label = '--' . $option->getName();
        $shortcut = $option->getShortcut();

        if ($shortcut !== null) {
            $label = '-' . $shortcut . ', ' . $label;
        }

        return $label;
    }

    private static function valueMode(InputOption $option): string
    {
        if (!$option->acceptValue()) {
            return 'none';
        }

        $mode = $option->isValueRequired() ? 'required' : 'optional';

        if ($option->isArray()) {
            $mode .= ', array';
        }

        return $mode;
    }

    private static function formatValue(mixed $value): string
    {
        if ($value === null) {
            return 'null';
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_array($value)) {
            $encoded = json_encode($value);

            return $encoded === false ? '[]' : $encoded;
        }

        if (is_scalar($value)) {
            return (string) $value;
        }

        return get_debug_type($value);
    }
}
