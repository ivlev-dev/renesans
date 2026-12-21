<?php

declare(strict_types=1);

namespace Renesans\Mailer\Notification;

use Renesans\Mailer\Exception\NotificationException;
use Renesans\Mailer\MailMessage;

/**
 * Base notification implementation.
 *
 * Defaults to the `mail` channel and 3 attempts when queued. Override
 * `toMail()`, `toArray()` and (optionally) `via()` and `maxAttempts()`.
 */
abstract class Notification implements NotificationInterface
{
    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        throw new NotificationException(sprintf(
            'Notification %s does not implement toMail()',
            $this::class,
        ));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [];
    }

    /**
     * Maximum delivery attempts passed to the queue adapter.
     */
    public function maxAttempts(): int
    {
        return 3;
    }
}
