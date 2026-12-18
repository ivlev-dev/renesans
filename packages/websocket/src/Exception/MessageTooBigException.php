<?php

declare(strict_types=1);

namespace Renesans\WebSocket\Exception;

final class MessageTooBigException extends ProtocolException
{
    public function __construct(string $message = 'Message too big', ?\Throwable $previous = null)
    {
        parent::__construct($message, 1009, $previous);
    }
}
