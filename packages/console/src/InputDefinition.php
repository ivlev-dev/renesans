<?php

declare(strict_types=1);

namespace Renesans\Console;

use InvalidArgumentException;
use Renesans\Console\Exception\ConsoleException;
use Renesans\Console\Exception\InvalidInputException;

final class InputDefinition
{
    /** @var array<string, InputArgument> */
    private array $arguments = [];

    /** @var array<string, InputOption> */
    private array $options = [];

    /** @var array<string, string> */
    private array $shortcuts = [];

    /** @var array<string, mixed> */
    private array $optionDefaults = [];

    /** @var array<string, mixed> */
    private array $argumentDefaults = [];

    /** @var array<string, bool> */
    private array $optionAcceptsValue = [];

    /** @var array<string, bool> */
    private array $optionRequiresValue = [];

    /** @var array<string, bool> */
    private array $optionIsArray = [];

    /** @var array<string, bool> */
    private array $argumentIsArray = [];

    /** @var array<string, bool> */
    private array $argumentIsRequired = [];

    public function addArgument(InputArgument $argument): self
    {
        $name = $argument->getName();

        if (isset($this->arguments[$name])) {
            throw new ConsoleException(sprintf('An argument named "%s" already exists', $name));
        }

        if ($argument->isRequired()) {
            foreach ($this->arguments as $existing) {
                if (!$existing->isRequired()) {
                    throw new ConsoleException('Cannot add a required argument after an optional one');
                }
            }
        }

        $this->arguments[$name] = $argument;
        $this->argumentDefaults[$name] = $argument->getDefault();
        $this->argumentIsArray[$name] = $argument->isArray();
        $this->argumentIsRequired[$name] = $argument->isRequired();

        return $this;
    }

    public function addOption(InputOption $option): self
    {
        $name = $option->getName();

        if (isset($this->options[$name])) {
            throw new ConsoleException(sprintf('An option named "%s" already exists', $name));
        }

        $shortcut = $option->getShortcut();

        if ($shortcut !== null && isset($this->shortcuts[$shortcut])) {
            throw new ConsoleException(sprintf('An option with shortcut "%s" already exists', $shortcut));
        }

        $this->options[$name] = $option;
        $this->optionDefaults[$name] = $option->getDefault();
        $acceptValue = $option->acceptValue();
        $this->optionAcceptsValue[$name] = $acceptValue;
        $this->optionRequiresValue[$name] = $acceptValue && $option->isValueRequired();
        $this->optionIsArray[$name] = $option->isArray();

        if ($shortcut !== null) {
            $this->shortcuts[$shortcut] = $name;
        }

        return $this;
    }

    /**
     * @return array<string, InputArgument>
     */
    public function getArguments(): array
    {
        return $this->arguments;
    }

    /**
     * @return array<string, InputOption>
     */
    public function getOptions(): array
    {
        return $this->options;
    }

    public function hasArgument(string $name): bool
    {
        return isset($this->arguments[$name]);
    }

    public function getArgument(string $name): InputArgument
    {
        if (!isset($this->arguments[$name])) {
            throw new InvalidArgumentException(sprintf('The argument "%s" does not exist', $name));
        }

        return $this->arguments[$name];
    }

    public function hasOption(string $name): bool
    {
        return isset($this->options[$name]);
    }

    public function getOption(string $name): InputOption
    {
        if (!isset($this->options[$name])) {
            throw new InvalidArgumentException(sprintf('The option "%s" does not exist', $name));
        }

        return $this->options[$name];
    }

    /**
     * @param list<string> $tokens
     */
    public function parse(array $tokens): Input
    {
        $optionValues = $this->optionDefaults;

        /** @var array<string, true> $providedOptions */
        $providedOptions = [];
        /** @var list<string> $positionals */
        $positionals = [];
        $parseOptions = true;
        $count = count($tokens);

        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];

            if (!$parseOptions || $token === '' || $token[0] !== '-') {
                $positionals[] = $token;
                continue;
            }

            if ($token === '--') {
                $parseOptions = false;
                continue;
            }

            $length = strlen($token);

            if ($length > 2 && $token[1] === '-') {
                $this->parseLongOption(
                    substr($token, 2),
                    $tokens,
                    $i,
                    $optionValues,
                    $providedOptions,
                );
                continue;
            }

            if ($length > 1 && $token[1] !== '-') {
                $this->parseShortOption(
                    substr($token, 1),
                    $tokens,
                    $i,
                    $optionValues,
                    $providedOptions,
                );
                continue;
            }

            $positionals[] = $token;
        }

        return $this->createInput($positionals, $optionValues, $providedOptions);
    }

    /**
     * @param list<string> $tokens
     * @param array<string, mixed> $optionValues
     * @param array<string, true> $providedOptions
     */
    private function parseLongOption(
        string $body,
        array $tokens,
        int &$index,
        array &$optionValues,
        array &$providedOptions,
    ): void {
        $equalsPosition = strpos($body, '=');

        if ($equalsPosition !== false) {
            $name = substr($body, 0, $equalsPosition);
            $hasInlineValue = true;
            $inlineValue = substr($body, $equalsPosition + 1);
        } else {
            $name = $body;
            $hasInlineValue = false;
            $inlineValue = '';
        }

        if (!isset($this->options[$name])) {
            throw new InvalidInputException(sprintf('The option "--%s" does not exist', $name));
        }

        $option = $this->options[$name];

        if (!($this->optionAcceptsValue[$name] ?? $option->acceptValue())) {
            if ($hasInlineValue) {
                throw new InvalidInputException(sprintf('The option "--%s" does not accept a value', $name));
            }

            $optionValues[$name] = true;
            $providedOptions[$name] = true;

            return;
        }

        if ($hasInlineValue) {
            $value = $inlineValue;
        } elseif ($this->optionRequiresValue[$name] ?? $option->isValueRequired()) {
            $next = $index + 1;

            if ($next >= count($tokens)) {
                throw new InvalidInputException(sprintf('The option "--%s" requires a value', $name));
            }

            $index = $next;
            $value = (string) $tokens[$next];
        } else {
            $value = true;
        }

        if ($this->optionIsArray[$name] ?? $option->isArray()) {
            if (!isset($providedOptions[$name])) {
                $optionValues[$name] = [];
            }

            /** @var list<mixed> $current */
            $current = is_array($optionValues[$name]) ? $optionValues[$name] : [];
            $current[] = $value;
            $optionValues[$name] = $current;
        } else {
            $optionValues[$name] = $value;
        }

        $providedOptions[$name] = true;
    }

    /**
     * @param list<string> $tokens
     * @param array<string, mixed> $optionValues
     * @param array<string, true> $providedOptions
     */
    private function parseShortOption(
        string $body,
        array $tokens,
        int &$index,
        array &$optionValues,
        array &$providedOptions,
    ): void {
        $length = strlen($body);

        for ($position = 0; $position < $length; $position++) {
            $shortcut = $body[$position];

            if (!isset($this->shortcuts[$shortcut])) {
                throw new InvalidInputException(sprintf('The option "-%s" does not exist', $shortcut));
            }

            $name = $this->shortcuts[$shortcut];
            $option = $this->options[$name];

            if (!($this->optionAcceptsValue[$name] ?? $option->acceptValue())) {
                if ($position + 1 < $length && $body[$position + 1] === '=') {
                    throw new InvalidInputException(
                        sprintf('The option "-%s" does not accept a value', $shortcut),
                    );
                }

                $optionValues[$name] = true;
                $providedOptions[$name] = true;
                continue;
            }

            $rest = substr($body, $position + 1);

            if ($rest !== '') {
                if ($rest[0] === '=') {
                    $value = substr($rest, 1);
                } else {
                    $value = $rest;
                }
            } elseif ($this->optionRequiresValue[$name] ?? $option->isValueRequired()) {
                $next = $index + 1;

                if ($next >= count($tokens)) {
                    throw new InvalidInputException(
                        sprintf('The option "-%s" requires a value', $shortcut),
                    );
                }

                $index = $next;
                $value = (string) $tokens[$next];
            } else {
                $value = true;
            }

            if ($this->optionIsArray[$name] ?? $option->isArray()) {
                if (!isset($providedOptions[$name])) {
                    $optionValues[$name] = [];
                }

                /** @var list<mixed> $current */
                $current = is_array($optionValues[$name]) ? $optionValues[$name] : [];
                $current[] = $value;
                $optionValues[$name] = $current;
            } else {
                $optionValues[$name] = $value;
            }

            $providedOptions[$name] = true;

            return;
        }
    }

    /**
     * @param list<string> $positionals
     * @param array<string, mixed> $optionValues
     * @param array<string, true> $providedOptions
     */
    private function createInput(array $positionals, array $optionValues, array $providedOptions): Input
    {
        $argumentValues = [];
        $position = 0;
        $positionalCount = count($positionals);

        foreach ($this->arguments as $name => $argument) {
            $argumentValues[$name] = $this->argumentDefaults[$name];

            if ($this->argumentIsArray[$name] ?? $argument->isArray()) {
                if ($position < $positionalCount) {
                    $argumentValues[$name] = array_slice($positionals, $position);
                    $position = $positionalCount;
                } elseif ($this->argumentIsRequired[$name] ?? $argument->isRequired()) {
                    throw new InvalidInputException(
                        sprintf('Not enough arguments (missing: "%s")', $name),
                    );
                }

                continue;
            }

            if ($position < $positionalCount) {
                $argumentValues[$name] = $positionals[$position];
                $position++;
                continue;
            }

            if ($this->argumentIsRequired[$name] ?? $argument->isRequired()) {
                throw new InvalidInputException(sprintf('Not enough arguments (missing: "%s")', $name));
            }
        }

        if ($position < $positionalCount) {
            $extra = array_slice($positionals, $position);
            throw new InvalidInputException(
                sprintf('Too many arguments (unexpected: "%s")', implode('", "', $extra)),
            );
        }

        return new Input($argumentValues, $optionValues, $providedOptions);
    }
}
