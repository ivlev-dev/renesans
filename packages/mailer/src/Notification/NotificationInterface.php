<?php

declare(strict_types=1);

namespace Renesans\Mailer\Notification;

use Renesans\Mailer\MailMessage;

interface NotificationInterface
{
    /**
     * Channels that should deliver this notification (e.g. `mail`, `memory`, `database`).
     *
     * @return list<string>
     */
    public function via(object $notifiable): array;

    /**
     * Build the mail representation of the notification.
     *
     * @throws \Renesans\Mailer\Exception\NotificationException
     */
    public function toMail(object $notifiable): MailMessage;

    /**
     * Array representation used by database/log channels.
     *
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array;
}
