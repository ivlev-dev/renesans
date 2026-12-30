<?php

declare(strict_types=1);

namespace Renesans\Webhooks;

use InvalidArgumentException;

final class InMemoryWebhookDeliveryStore implements ClaimableWebhookDeliveryStoreInterface
{
    public function claim(
        string $deliveryId,
        ?WebhookDeliveryRecord $candidate,
        int $now,
        int $leaseUntil,
    ): ?WebhookDeliveryRecord {
        $existing = $this->records[$deliveryId] ?? null;

        if ($existing !== null) {
            if ($existing->terminal || !$existing->isDue($now)) {
                return null;
            }

            $claimed = $existing->withAttempt(
                attempts: $existing->attempts,
                nextAttemptAt: max($now, $leaseUntil),
                lastStatusCode: $existing->lastStatusCode,
                lastError: $existing->lastError,
                terminal: false,
                updatedAt: $now,
                lastResponseSnippet: $existing->lastResponseSnippet,
            );
            $this->records[$deliveryId] = $claimed;

            return $claimed;
        }

        if ($candidate === null) {
            return null;
        }

        $claimed = $candidate->withAttempt(
            attempts: $candidate->attempts,
            nextAttemptAt: max($now, $leaseUntil),
            lastStatusCode: $candidate->lastStatusCode,
            lastError: $candidate->lastError,
            terminal: false,
            updatedAt: $now,
            lastResponseSnippet: $candidate->lastResponseSnippet,
        );
        $this->records[$deliveryId] = $claimed;

        return $claimed;
    }

    /** @var array<string, WebhookDeliveryRecord> */
    private array $records = [];

    public function save(WebhookDeliveryRecord $record): void
    {
        $this->records[$record->deliveryId] = $record;
    }

    public function find(string $deliveryId): ?WebhookDeliveryRecord
    {
        return $this->records[$deliveryId] ?? null;
    }

    /**
     * @return list<WebhookDeliveryRecord>
     */
    public function listFailed(?int $limit = null): array
    {
        return self::paginate(self::sorted(array_values($this->records)), $limit);
    }

    /**
     * @return list<WebhookDeliveryRecord>
     */
    public function listDue(int $now, ?int $limit = null): array
    {
        $due = [];

        foreach ($this->records as $record) {
            if ($record->isDue($now)) {
                $due[] = $record;
            }
        }

        return self::paginate(self::sorted($due), $limit);
    }

    public function deleteFailed(string $deliveryId): bool
    {
        if (!isset($this->records[$deliveryId])) {
            return false;
        }

        unset($this->records[$deliveryId]);

        return true;
    }

    public function count(): int
    {
        return count($this->records);
    }

    public function clear(): void
    {
        $this->records = [];
    }

    /**
     * @param list<WebhookDeliveryRecord> $records
     * @return list<WebhookDeliveryRecord>
     */
    private static function sorted(array $records): array
    {
        usort($records, static function (WebhookDeliveryRecord $a, WebhookDeliveryRecord $b): int {
            return [$a->nextAttemptAt, $a->createdAt, $a->deliveryId]
                <=> [$b->nextAttemptAt, $b->createdAt, $b->deliveryId];
        });

        return $records;
    }

    /**
     * @param list<WebhookDeliveryRecord> $records
     * @return list<WebhookDeliveryRecord>
     */
    private static function paginate(array $records, ?int $limit): array
    {
        if ($limit !== null) {
            if ($limit < 0) {
                throw new InvalidArgumentException('Webhook delivery list limit must not be negative');
            }

            if ($limit === 0) {
                return [];
            }

            return array_slice($records, 0, $limit);
        }

        return $records;
    }
}
