<?php

declare(strict_types=1);

namespace Renesans\Console;

use InvalidArgumentException;

final class InputArgument
{
    private const NAME_PATTERN = '/^[a-z][a-z0-9_-]*$/';

    private readonly string $name;

    private readonly string $description;

    private readonly bool $required;

    private readonly mixed $default;

    private readonly bool $isArray;

    public function __construct(
        string $name,
        string $description = '',
        bool $required = false,
        mixed $default = null,
        bool $isArray = false,
    ) {
        if (preg_match(self::NAME_PATTERN, $name) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid argument name "%s"', $name));
        }

        if ($required && $default !== null) {
            throw new InvalidArgumentException('Required arguments cannot have a default value');
        }

        if ($isArray) {
            if ($default === null) {
                $default = [];
            } elseif (!is_array($default)) {
                throw new InvalidArgumentException('Array argument default value must be an array');
            }
        }

        $this->name = $name;
        $this->description = $description;
        $this->required = $required;
        $this->default = $default;
        $this->isArray = $isArray;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getDescription(): string
    {
        return $this->description;
    }

    public function isRequired(): bool
    {
        return $this->required;
    }

    public function getDefault(): mixed
    {
        return $this->default;
    }

    public function isArray(): bool
    {
        return $this->isArray;
    }
}
