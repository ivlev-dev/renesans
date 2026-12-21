<?php

declare(strict_types=1);

namespace Renesans\WebSocket\Broadcast;

/**
 * In-process pub/sub fan-out shared by InMemoryBroadcastBridge instances.
 * Messages are delivered synchronously to every listener (including the
 * publisher's listeners), which mirrors Redis PUBLISH/SUBSCRIBE behavior;
 * WebSocketHub filters its own origin to avoid duplicate delivery.
 */
final class InMemoryBroadcastBroker
{
    /** @var array<string, array<int, callable(string, string): mixed>> */
    private array $listeners = [];

    private int $nextId = 1;

    public function subscribe(string $channel, callable $onMessage): int
    {
        if ($channel === '') {
            throw new \InvalidArgumentException('Channel name must not be empty');
        }

        $id = $this->nextId++;
        $this->listeners[$channel][$id] = $onMessage;

        return $id;
    }

    public function unsubscribe(string $channel, int $subscriptionId): void
    {
        unset($this->listeners[$channel][$subscriptionId]);

        if (isset($this->listeners[$channel]) && $this->listeners[$channel] === []) {
            unset($this->listeners[$channel]);
        }
    }

    public function publish(string $channel, string $message): void
    {
        if ($channel === '') {
            throw new \InvalidArgumentException('Channel name must not be empty');
        }

        $listeners = $this->listeners[$channel] ?? [];

        foreach ($listeners as $listener) {
            $listener($channel, $message);
        }
    }

    public function subscriberCount(string $channel): int
    {
        return \count($this->listeners[$channel] ?? []);
    }
}
