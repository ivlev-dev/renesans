<?php

declare(strict_types=1);

namespace Renesans\Mailer\Notification;

use Closure;

/**
 * Queue adapter backed by a callable:
 * `function (object $notifiable, NotificationInterface $notification, ?int $delay, int $maxAttempts): void`.
 */
final class CallbackNotificationQueue implements NotificationQueueInterface
{
    /**
     * @var Closure(object, NotificationInterface, ?int, int): void
     */
    private readonly Closure $callback;

    /**
     * @param callable(object, NotificationInterface, ?int, int): void $callback
     */
    public function __construct(callable $callback)
    {
        $this->callback = Closure::fromCallable($callback);
    }

    public function enqueue(
        object $notifiable,
        NotificationInterface $notification,
        ?int $delay = null,
        int $maxAttempts = 3,
    ): void {
        ($this->callback)($notifiable, $notification, $delay, $maxAttempts);
    }
}
