<?php

declare(strict_types=1);

namespace Renesans\Console;

use Renesans\Console\Command\HelpCommand;
use Renesans\Console\Command\ListCommand;
use Renesans\Console\Exception\CommandNotFoundException;
use Renesans\Console\Exception\ConsoleException;
use Renesans\Console\Exception\InvalidInputException;
use Throwable;

final class Console
{
    /** @var array<string, CommandInterface> */
    private array $commands = [];

    private readonly ListCommand $listCommand;

    private readonly HelpCommand $helpCommand;

    /** @var list<InputOption>|null */
    private ?array $globalOptions = null;

    public function __construct()
    {
        $this->listCommand = new ListCommand($this);
        $this->helpCommand = new HelpCommand($this);
        $this->add($this->listCommand);
        $this->add($this->helpCommand);
    }

    public function add(CommandInterface $command): self
    {
        $name = $command->name();

        if (trim($name) === '') {
            throw new ConsoleException('Command name cannot be empty');
        }

        if (isset($this->commands[$name])) {
            throw new ConsoleException(sprintf('Command "%s" already exists', $name));
        }

        $this->commands[$name] = $command;

        return $this;
    }

    public function get(string $name): CommandInterface
    {
        if (!isset($this->commands[$name])) {
            throw new CommandNotFoundException(sprintf('Command "%s" is not defined.', $name));
        }

        return $this->commands[$name];
    }

    public function has(string $name): bool
    {
        return isset($this->commands[$name]);
    }

    /**
     * @return array<string, CommandInterface>
     */
    public function commands(): array
    {
        $commands = $this->commands;
        ksort($commands, \SORT_STRING);

        return $commands;
    }

    /**
     * @param list<string>|null $argv
     */
    public function run(?array $argv = null, ?Output $output = null, ?Interaction $interaction = null): int
    {
        $output ??= new Output();
        $rawArgv = $argv ?? $_SERVER['argv'] ?? [];
        $tokens = [];
        foreach ($rawArgv as $value) {
            if (is_string($value)) {
                $tokens[] = $value;
            }
        }
        $tokens = array_slice($tokens, 1);

        try {
            if ($tokens === [] || $tokens[0] === '--help' || $tokens[0] === '-h') {
                $command = $this->listCommand;
                $commandTokens = [];
            } else {
                $name = (string) $tokens[0];
                $resolved = $this->commands[$name] ?? null;

                if ($resolved === null) {
                    $output->writelnError(sprintf('Command "%s" is not defined.', $name));

                    return 2;
                }

                $command = $resolved;
                $commandTokens = array_slice($tokens, 1);
            }

            $definition = $this->buildDefinition($command);
            $input = $definition->parse($commandTokens);
            $this->applyGlobalOptions($input, $output);

            if ($this->isOptionEnabled($input, 'help')) {
                $this->helpCommand->renderCommand($command, $output);

                return 0;
            }

            $noInteraction = $this->isOptionEnabled($input, 'no-interaction');

            if ($command instanceof InteractiveCommandInterface && !$noInteraction) {
                $interaction ??= new Interaction(null, $output);
                $command->interact($input, $output, $interaction);
            }

            return $command->execute($input, $output);
        } catch (InvalidInputException|CommandNotFoundException $error) {
            $output->writelnError($error->getMessage());

            return 2;
        } catch (Throwable $error) {
            if ($output->getVerbosity() >= Output::VERBOSITY_VERBOSE) {
                $output->writelnError($error->getMessage() !== '' ? $error->getMessage() : $error::class);
            } else {
                $output->writelnError('Command failed with an internal error.');
            }

            return 1;
        }
    }

    public function buildDefinition(CommandInterface $command): InputDefinition
    {
        $definition = new InputDefinition();
        $command->configure($definition);

        foreach ($this->globalOptions() as $option) {
            $this->addGlobalOption($definition, $option);
        }

        return $definition;
    }

    /**
     * @return list<InputOption>
     */
    private function globalOptions(): array
    {
        return $this->globalOptions ??= [
            new InputOption('help', 'h', InputOption::VALUE_NONE, 'Display help for the command'),
            new InputOption('quiet', 'q', InputOption::VALUE_NONE, 'Do not output any message'),
            new InputOption('verbose', 'v', InputOption::VALUE_NONE, 'Increase verbosity of messages'),
            new InputOption('no-interaction', 'n', InputOption::VALUE_NONE, 'Do not ask any interactive question'),
            new InputOption('ansi', null, InputOption::VALUE_NONE, 'Force ANSI output'),
            new InputOption('no-ansi', null, InputOption::VALUE_NONE, 'Disable ANSI output'),
        ];
    }

    private function addGlobalOption(InputDefinition $definition, InputOption $option): void
    {
        if ($definition->hasOption($option->getName())) {
            return;
        }

        $shortcut = $option->getShortcut();

        if ($shortcut !== null) {
            foreach ($definition->getOptions() as $existing) {
                if ($existing->getShortcut() === $shortcut) {
                    return;
                }
            }
        }

        $definition->addOption($option);
    }

    private function applyGlobalOptions(Input $input, Output $output): void
    {
        if ($this->isOptionEnabled($input, 'verbose')) {
            $output->setVerbosity(Output::VERBOSITY_VERBOSE);
        }

        if ($this->isOptionEnabled($input, 'quiet')) {
            $output->setQuiet(true);
        }

        if ($this->isOptionEnabled($input, 'ansi')) {
            $output->setDecorated(true);
        }

        if ($this->isOptionEnabled($input, 'no-ansi')) {
            $output->setDecorated(false);
        }
    }

    private function isOptionEnabled(Input $input, string $name): bool
    {
        $options = $input->getOptions();

        return ($options[$name] ?? null) === true;
    }
}
