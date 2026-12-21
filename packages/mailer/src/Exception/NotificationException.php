<?php

declare(strict_types=1);

namespace Renesans\Mailer\Exception;

class NotificationException extends MailerException
{
    /**
     * @param array<string, \Throwable> $failures
     */
    public function __construct(
        string $message,
        private readonly array $failures = [],
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    /**
     * Channel failures collected while dispatching a notification.
     *
     * @return array<string, \Throwable>
     */
    public function failures(): array
    {
        return $this->failures;
    }
}
