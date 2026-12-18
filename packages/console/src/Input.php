<?php

declare(strict_types=1);

namespace Renesans\Console;

use InvalidArgumentException;

final class Input
{
    /**
     * @var array<string, mixed>
     */
    private readonly array $arguments;

    /**
     * @var array<string, mixed>
     */
    private readonly array $options;

    /**
     * @var array<string, true>
     */
    private readonly array $providedOptions;

    /**
     * @param array<string, mixed> $arguments
     * @param array<string, mixed> $options
     * @param array<string, true> $providedOptions
     */
    public function __construct(array $arguments = [], array $options = [], array $providedOptions = [])
    {
        $this->arguments = $arguments;
        $this->options = $options;
        $this->providedOptions = $providedOptions;
    }

    public function hasArgument(string $name): bool
    {
        return array_key_exists($name, $this->arguments);
    }

    public function getArgument(string $name): mixed
    {
        if (!array_key_exists($name, $this->arguments)) {
            throw new InvalidArgumentException(sprintf('The argument "%s" does not exist', $name));
        }

        return $this->arguments[$name];
    }

    /**
     * @return array<string, mixed>
     */
    public function getArguments(): array
    {
        return $this->arguments;
    }

    public function hasOption(string $name): bool
    {
        return array_key_exists($name, $this->providedOptions);
    }

    public function getOption(string $name): mixed
    {
        if (!array_key_exists($name, $this->options)) {
            throw new InvalidArgumentException(sprintf('The option "%s" does not exist', $name));
        }

        return $this->options[$name];
    }

    /**
     * @return array<string, mixed>
     */
    public function getOptions(): array
    {
        return $this->options;
    }
}
