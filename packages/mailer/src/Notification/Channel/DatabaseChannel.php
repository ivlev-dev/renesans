<?php

declare(strict_types=1);

namespace Renesans\Mailer\Notification\Channel;

use Closure;
use Renesans\Mailer\Notification\ChannelInterface;
use Renesans\Mailer\Notification\NotificationInterface;
use Renesans\Mailer\Notification\NotificationStoreInterface;

/**
 * Stores notification payloads through a NotificationStoreInterface or a
 * callable sink `(object $notifiable, NotificationInterface $notification, array $data): void`.
 */
final class DatabaseChannel implements ChannelInterface
{
    /**
     * @var Closure(object, NotificationInterface, array<string, mixed>): void
     */
    private readonly Closure $store;

    /**
     * @param NotificationStoreInterface|callable(object, NotificationInterface, array<string, mixed>): void $store
     */
    public function __construct(NotificationStoreInterface|callable $store)
    {
        if ($store instanceof NotificationStoreInterface) {
            $this->store = static function (
                object $notifiable,
                NotificationInterface $notification,
                array $data,
            ) use ($store): void {
                $store->store($notifiable, $notification, $data);
            };
        } else {
            $this->store = Closure::fromCallable($store);
        }
    }

    public function send(object $notifiable, NotificationInterface $notification): void
    {
        $data = $notification->toArray($notifiable);
        ($this->store)($notifiable, $notification, $data);
    }
}
