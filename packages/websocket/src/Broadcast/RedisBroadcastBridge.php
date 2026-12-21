<?php

declare(strict_types=1);

namespace Renesans\WebSocket\Broadcast;

/**
 * Adapter for Redis (or any other) pub/sub using callables, so this package
 * does not require renesans/redis. Typical wiring:
 *
 *   new RedisBroadcastBridge(
 *       static fn (string $channel, string $message) => $client->publish($channel, $message),
 *       static fn (string $channel, callable $onMessage) => $client->subscribe(
 *           [$channel],
 *           static fn (string $channel, string $message): mixed => $onMessage($channel, $message),
 *       ),
 *   )
 *
 * Required optional dependency for that wiring: renesans/redis.
 */
final class RedisBroadcastBridge implements PubSubBroadcastBridgeInterface
{
    /** @var callable(string, string): mixed */
    private $publisher;

    /** @var callable(string, callable(string, string): mixed): mixed */
    private $subscriber;

    /**
     * @param callable(string, string): mixed $publisher
     * @param callable(string, callable(string, string): mixed): mixed $subscriber
     */
    public function __construct(callable $publisher, callable $subscriber)
    {
        $this->publisher = $publisher;
        $this->subscriber = $subscriber;
    }

    public function publish(string $channel, string $message): void
    {
        if ($channel === '') {
            throw new \InvalidArgumentException('Channel name must not be empty');
        }

        ($this->publisher)($channel, $message);
    }

    public function subscribe(string $channel, callable $onMessage): void
    {
        if ($channel === '') {
            throw new \InvalidArgumentException('Channel name must not be empty');
        }

        ($this->subscriber)($channel, $onMessage);
    }
}
