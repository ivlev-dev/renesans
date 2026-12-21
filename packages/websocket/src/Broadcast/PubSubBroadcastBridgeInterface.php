<?php

declare(strict_types=1);

namespace Renesans\WebSocket\Broadcast;

/**
 * Minimal pub/sub abstraction for multi-worker WebSocket broadcasts.
 * The interface intentionally does not depend on Redis: callers can wrap
 * RedisClient, another broker or an in-memory loopback implementation.
 */
interface PubSubBroadcastBridgeInterface
{
    public function publish(string $channel, string $message): void;

    /**
     * Subscribes to a channel. Implementations may block while listening
     * (for example Redis SUBSCRIBE) or return immediately after registering
     * a listener (in-memory loopback). Returning false from the listener
     * should stop a blocking subscription when supported by the backend.
     *
     * @param callable(string $channel, string $message): mixed $onMessage
     */
    public function subscribe(string $channel, callable $onMessage): void;
}
