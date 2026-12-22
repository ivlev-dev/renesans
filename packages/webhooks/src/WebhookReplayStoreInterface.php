<?php

declare(strict_types=1);

namespace Renesans\Webhooks;

/**
 * Replay/idempotency guard for incoming webhook deliveries.
 *
 * Implementations must atomically record the first occurrence of a webhook id
 * within the TTL window and return false for duplicate deliveries. For
 * multi-worker deployments use a shared backend (Redis SET NX EX, database
 * unique constraint, etc.) instead of InMemoryWebhookReplayStore.
 */
interface WebhookReplayStoreInterface
{
    /**
     * Records the webhook id and returns true when it was not seen before,
     * or false when it is a replay within the TTL window.
     */
    public function remember(string $webhookId, int $now, int $ttlSeconds): bool;
}
