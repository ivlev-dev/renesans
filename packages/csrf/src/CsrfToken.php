<?php

declare(strict_types=1);

namespace Renesans\Csrf;

use InvalidArgumentException;
use Stringable;

final readonly class CsrfToken implements Stringable
{
    public function __construct(public string $value)
    {
        if ($value === '') {
            throw new InvalidArgumentException('CSRF token must not be empty');
        }
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
