<?php

declare(strict_types=1);

namespace Renesans\Redis\Exception;

final class CommandException extends RedisException
{
    public function __construct(
        string $message,
        public readonly string $errorType = 'ERR',
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
