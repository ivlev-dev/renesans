<?php

declare(strict_types=1);

namespace Renesans\Redis\Internal;

use Renesans\Redis\Exception\CommandException;

final class RespError
{
    public function __construct(
        public readonly string $type,
        public readonly string $message,
    ) {
    }

    public function toException(): CommandException
    {
        return new CommandException($this->message !== '' ? $this->message : $this->type, $this->type);
    }
}
