<?php

declare(strict_types=1);

namespace Renesans\Queue\Exception;

final class IsolatedHandlerException extends QueueException
{
    public function __construct(
        private readonly string $errorClass,
        private readonly string $errorMessage,
    ) {
        parent::__construct($errorMessage);
    }

    public function errorClass(): string
    {
        return $this->errorClass;
    }

    public function errorMessage(): string
    {
        return $this->errorMessage;
    }
}
