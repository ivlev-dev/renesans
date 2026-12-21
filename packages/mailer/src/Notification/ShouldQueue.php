<?php

declare(strict_types=1);

namespace Renesans\Mailer\Notification;

/**
 * Marker for notifications that must be queued via NotificationManager::send()
 * instead of being delivered synchronously.
 *
 * Notifications implementing `Renesans\Queue\ShouldQueue` (any interface named
 * `ShouldQueue`) are detected as well without requiring the queue package.
 */
interface ShouldQueue
{
}
