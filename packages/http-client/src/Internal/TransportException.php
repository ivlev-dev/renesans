<?php

declare(strict_types=1);

namespace Renesans\Http\Client\Internal;

final class TransportException extends \RuntimeException
{
    public function __construct(
        string $message,
        private readonly bool $timedOut = false,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public function isTimeout(): bool
    {
        return $this->timedOut;
    }
}
