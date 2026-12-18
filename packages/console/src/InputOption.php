<?php

declare(strict_types=1);

namespace Renesans\Console;

use InvalidArgumentException;

final class InputOption
{
    public const VALUE_NONE = 1;

    public const VALUE_REQUIRED = 2;

    public const VALUE_OPTIONAL = 4;

    public const VALUE_IS_ARRAY = 8;

    private const NAME_PATTERN = '/^[a-z][a-z0-9_-]*$/';

    private const SHORTCUT_PATTERN = '/^[A-Za-z0-9]$/';

    private const ALL_MODES = self::VALUE_NONE | self::VALUE_REQUIRED | self::VALUE_OPTIONAL | self::VALUE_IS_ARRAY;

    private readonly string $name;

    private readonly ?string $shortcut;

    private readonly int $mode;

    private readonly string $description;

    private readonly mixed $default;

    public function __construct(
        string $name,
        ?string $shortcut = null,
        int $mode = self::VALUE_NONE,
        string $description = '',
        mixed $default = null,
    ) {
        if (preg_match(self::NAME_PATTERN, $name) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid option name "%s"', $name));
        }

        if ($shortcut !== null && preg_match(self::SHORTCUT_PATTERN, $shortcut) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid option shortcut "%s"', $shortcut));
        }

        self::validateMode($mode, $name);

        if ($mode === self::VALUE_NONE) {
            if ($default === null) {
                $default = false;
            }
        } elseif (($mode & self::VALUE_IS_ARRAY) !== 0) {
            if ($default === null) {
                $default = [];
            } elseif (!is_array($default)) {
                throw new InvalidArgumentException('Array option default value must be an array');
            }
        } elseif ($default !== null && !is_scalar($default)) {
            throw new InvalidArgumentException('Option default value must be a scalar or null');
        }

        $this->name = $name;
        $this->shortcut = $shortcut;
        $this->mode = $mode;
        $this->description = $description;
        $this->default = $default;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getShortcut(): ?string
    {
        return $this->shortcut;
    }

    public function getDescription(): string
    {
        return $this->description;
    }

    public function getDefault(): mixed
    {
        return $this->default;
    }

    public function acceptValue(): bool
    {
        return $this->isValueRequired() || $this->isValueOptional();
    }

    public function isValueRequired(): bool
    {
        return ($this->mode & self::VALUE_REQUIRED) !== 0;
    }

    public function isValueOptional(): bool
    {
        return ($this->mode & self::VALUE_OPTIONAL) !== 0;
    }

    public function isArray(): bool
    {
        return ($this->mode & self::VALUE_IS_ARRAY) !== 0;
    }

    public function isValueRequiredOrOptional(): bool
    {
        return $this->isValueRequired() || $this->isValueOptional();
    }

    private static function validateMode(int $mode, string $name): void
    {
        if ($mode === 0) {
            throw new InvalidArgumentException(sprintf('Option "%s" must have a value mode', $name));
        }

        if (($mode & ~self::ALL_MODES) !== 0) {
            throw new InvalidArgumentException(sprintf('Invalid mode for option "%s"', $name));
        }

        $hasNone = ($mode & self::VALUE_NONE) !== 0;
        $hasRequired = ($mode & self::VALUE_REQUIRED) !== 0;
        $hasOptional = ($mode & self::VALUE_OPTIONAL) !== 0;
        $hasArray = ($mode & self::VALUE_IS_ARRAY) !== 0;

        if ($hasNone && ($hasRequired || $hasOptional || $hasArray)) {
            throw new InvalidArgumentException(
                sprintf('Option "%s" cannot combine VALUE_NONE with a value mode or VALUE_IS_ARRAY', $name),
            );
        }

        if ($hasRequired && $hasOptional) {
            throw new InvalidArgumentException(
                sprintf('Option "%s" cannot combine VALUE_REQUIRED and VALUE_OPTIONAL', $name),
            );
        }

        if ($hasArray && !$hasRequired && !$hasOptional) {
            throw new InvalidArgumentException(
                sprintf('Option "%s" cannot use VALUE_IS_ARRAY without a value mode', $name),
            );
        }
    }
}
