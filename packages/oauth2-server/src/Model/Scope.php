<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Model;

use InvalidArgumentException;
use Stringable;

final readonly class Scope implements Stringable
{
    public string $name;

    public function __construct(string $name)
    {
        if ($name === '' || preg_match('/^[\x21\x23-\x2B\x2D-\x5B\x5D-\x7E]+$/', $name) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid scope token: "%s"', $name));
        }

        $this->name = $name;
    }

    public function toString(): string
    {
        return $this->name;
    }

    public function equals(self $other): bool
    {
        return $this->name === $other->name;
    }

    public function __toString(): string
    {
        return $this->name;
    }
}
