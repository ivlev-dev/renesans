<?php

declare(strict_types=1);

namespace Renesans\WebSocket\Broadcast;

final class InMemoryBroadcastBridge implements PubSubBroadcastBridgeInterface, ActiveSubscriptionBridgeInterface
{
    /** @var list<array{channel: string, id: int}> */
    private array $subscriptions = [];

    public function __construct(
        private readonly InMemoryBroadcastBroker $broker = new InMemoryBroadcastBroker(),
    ) {
    }

    public function publish(string $channel, string $message): void
    {
        $this->broker->publish($channel, $message);
    }

    public function subscribe(string $channel, callable $onMessage): void
    {
        $id = $this->broker->subscribe($channel, $onMessage);
        $this->subscriptions[] = ['channel' => $channel, 'id' => $id];
    }

    public function close(): void
    {
        foreach ($this->subscriptions as $subscription) {
            $this->broker->unsubscribe($subscription['channel'], $subscription['id']);
        }

        $this->subscriptions = [];
    }

    public function getBroker(): InMemoryBroadcastBroker
    {
        return $this->broker;
    }

    public function hasActiveSubscription(string $channel): bool
    {
        foreach ($this->subscriptions as $subscription) {
            if ($subscription['channel'] === $channel) {
                return true;
            }
        }

        return false;
    }
}
