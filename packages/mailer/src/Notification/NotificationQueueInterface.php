<?php

declare(strict_types=1);

namespace Renesans\Mailer\Notification;

/**
 * Optional adapter used to defer notification delivery to a queue.
 *
 * Integrate with `renesans/queue` by pushing a job that calls
 * `NotificationManager::sendNow($notifiable, $notification)` in its handler,
 * passing `$maxAttempts` to `Queue::push(..., maxAttempts: $maxAttempts)` and
 * `$delay` as `delaySeconds`.
 */
interface NotificationQueueInterface
{
    /**
     * @param object $notifiable Serialization of the notifiable is the adapter's responsibility.
     * @param int $maxAttempts Suggested queue attempts for retry via the queue worker.
     */
    public function enqueue(
        object $notifiable,
        NotificationInterface $notification,
        ?int $delay = null,
        int $maxAttempts = 3,
    ): void;
}
