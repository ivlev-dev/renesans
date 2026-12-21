<?php

declare(strict_types=1);

namespace Renesans\Mailer\Notification;

/**
 * Persistence sink for DatabaseChannel. Implement it with a database or any
 * other storage without coupling the mailer package to a database driver.
 */
interface NotificationStoreInterface
{
    /**
     * @param array<string, mixed> $data Result of NotificationInterface::toArray().
     */
    public function store(object $notifiable, NotificationInterface $notification, array $data): void;
}
