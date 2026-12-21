<?php

declare(strict_types=1);

namespace Renesans\Webhooks;

interface WebhookDeliveryStoreInterface
{
    /**
     * Upserts by deliveryId (idempotent for failed/DLQ records).
     */
    public function save(WebhookDeliveryRecord $record): void;

    public function find(string $deliveryId): ?WebhookDeliveryRecord;

    /**
     * All recorded failed deliveries (including terminal/exhausted ones), ordered by
     * nextAttemptAt, createdAt and deliveryId.
     *
     * @return list<WebhookDeliveryRecord>
     */
    public function listFailed(?int $limit = null): array;

    /**
     * Non-terminal deliveries whose nextAttemptAt is due at $now.
     *
     * @return list<WebhookDeliveryRecord>
     */
    public function listDue(int $now, ?int $limit = null): array;

    public function deleteFailed(string $deliveryId): bool;

    public function count(): int;
}
