<?php

declare(strict_types=1);

namespace Renesans\Mailer\Notification;

interface NotifiableInterface
{
    /**
     * Resolve routing information for a channel (e.g. email address for `mail`).
     */
    public function routeNotificationFor(string $channel, ?NotificationInterface $notification = null): mixed;
}
