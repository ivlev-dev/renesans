<?php

declare(strict_types=1);

namespace Renesans\Manticore\Exception;

class ManticoreException extends \RuntimeException
{
    public function __construct(
        string $message,
        private readonly int $status = 0,
        private readonly string $body = '',
        private readonly ?string $serverError = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $status, $previous);
    }

    public function getStatus(): int
    {
        return $this->status;
    }

    public function getBody(): string
    {
        return $this->body;
    }

    public function getServerError(): ?string
    {
        return $this->serverError;
    }
}
