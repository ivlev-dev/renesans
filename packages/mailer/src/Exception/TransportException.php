<?php

declare(strict_types=1);

namespace Renesans\Mailer\Exception;

use Throwable;

class TransportException extends MailerException
{
    public function __construct(
        string $message,
        public readonly ?string $stage = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public function getStage(): ?string
    {
        return $this->stage;
    }
}
