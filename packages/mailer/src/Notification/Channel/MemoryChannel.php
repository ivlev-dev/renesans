<?php

declare(strict_types=1);

namespace Renesans\Mailer\Notification\Channel;

use Renesans\Mailer\Notification\ChannelInterface;
use Renesans\Mailer\Notification\NotificationInterface;

/**
 * In-memory channel for tests and local inspection. Stores the notifiable,
 * the notification and its `toArray()` snapshot.
 */
class MemoryChannel implements ChannelInterface
{
    /**
     * @var list<array{
     *     notifiable: object,
     *     notification: NotificationInterface,
     *     data: array<string, mixed>,
     * }>
     */
    private array $records = [];

    public function send(object $notifiable, NotificationInterface $notification): void
    {
        $this->records[] = [
            'notifiable' => $notifiable,
            'notification' => $notification,
            'data' => $notification->toArray($notifiable),
        ];
    }

    /**
     * @return list<array{
     *     notifiable: object,
     *     notification: NotificationInterface,
     *     data: array<string, mixed>,
     * }>
     */
    public function records(): array
    {
        return $this->records;
    }

    /**
     * @return array{
     *     notifiable: object,
     *     notification: NotificationInterface,
     *     data: array<string, mixed>,
     * }|null
     */
    public function last(): ?array
    {
        $count = count($this->records);

        return $count === 0 ? null : $this->records[$count - 1];
    }

    /**
     * @return list<NotificationInterface>
     */
    public function notifications(): array
    {
        $notifications = [];

        foreach ($this->records as $record) {
            $notifications[] = $record['notification'];
        }

        return $notifications;
    }

    public function count(): int
    {
        return count($this->records);
    }

    public function clear(): void
    {
        $this->records = [];
    }
}
