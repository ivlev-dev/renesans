<?php

declare(strict_types=1);

namespace Renesans\Mailer\Exception;

final class SmtpException extends TransportException
{
    public function __construct(
        string $message,
        public readonly ?int $responseCode = null,
        ?string $stage = null,
    ) {
        parent::__construct($message, $stage);
    }

    public function getResponseCode(): ?int
    {
        return $this->responseCode;
    }
}
