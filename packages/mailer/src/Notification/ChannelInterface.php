<?php

declare(strict_types=1);

namespace Renesans\Mailer\Notification;

interface ChannelInterface
{
    public function send(object $notifiable, NotificationInterface $notification): void;
}
