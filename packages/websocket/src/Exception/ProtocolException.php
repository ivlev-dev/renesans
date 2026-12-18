<?php

declare(strict_types=1);

namespace Renesans\WebSocket\Exception;

class ProtocolException extends WebSocketException
{
    public function __construct(
        string $message = '',
        private readonly int $closeCode = 1002,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public function getCloseCode(): int
    {
        return $this->closeCode;
    }
}
