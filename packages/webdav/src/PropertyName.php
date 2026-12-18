<?php

declare(strict_types=1);

namespace Renesans\WebDav;

use InvalidArgumentException;

final readonly class PropertyName
{
    public function __construct(
        public string $namespace,
        public string $name,
    ) {
        if ($name === '') {
            throw new InvalidArgumentException('Property name must not be empty');
        }
    }

    public function key(): string
    {
        return $this->namespace . "\0" . $this->name;
    }

    public function equals(self $other): bool
    {
        return $this->namespace === $other->namespace && $this->name === $other->name;
    }
}
