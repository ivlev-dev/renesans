<?php

declare(strict_types=1);

namespace Renesans\Quic\Frame;

use InvalidArgumentException;

final readonly class NewTokenFrame implements Frame
{
    public function __construct(public string $token)
    {
        if ($token === '') {
            throw new InvalidArgumentException('NEW_TOKEN token must not be empty');
        }
    }
}
