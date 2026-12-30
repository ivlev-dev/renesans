<?php

declare(strict_types=1);

namespace Renesans\Webhooks;

use InvalidArgumentException;
use Renesans\Webhooks\Exception\WebhookException;
use Renesans\Webhooks\Exception\WebhookStoreException;
use Renesans\Webhooks\Internal\JournalFile;
use Renesans\Webhooks\Internal\JournalStore;

final class JsonFileWebhookDeliveryStore implements ClaimableWebhookDeliveryStoreInterface
{
    public const int DEFAULT_MAX_RECORDS = 10000;

    public const int DEFAULT_TERMINAL_RETENTION_SECONDS = 604800;

    public const int DEFAULT_COMPACT_AFTER_OPS = 1000;

    private const int VERSION = 1;

    private readonly JournalStore $log;

    private readonly ?int $maxRecords;

    private readonly ?int $terminalRetentionSeconds;

    public function __construct(
        string $path,
        ?int $maxRecords = self::DEFAULT_MAX_RECORDS,
        ?int $terminalRetentionSeconds = self::DEFAULT_TERMINAL_RETENTION_SECONDS,
        int $compactAfterOps = self::DEFAULT_COMPACT_AFTER_OPS,
    ) {
        if ($maxRecords !== null && $maxRecords < 1) {
            throw new InvalidArgumentException('Webhook delivery store maxRecords must be positive');
        }

        if ($terminalRetentionSeconds !== null && $terminalRetentionSeconds < 1) {
            throw new InvalidArgumentException('Webhook delivery store retention must be positive');
        }

        if ($compactAfterOps < 1) {
            throw new InvalidArgumentException('Webhook delivery store compaction threshold must be positive');
        }

        $this->maxRecords = $maxRecords;
        $this->terminalRetentionSeconds = $terminalRetentionSeconds;
        $this->log = new JournalStore(
            new JournalFile($path),
            'deliveries',
            self::decodeLegacyRecords(...),
            static function (mixed $value): mixed {
                if (!$value instanceof WebhookDeliveryRecord) {
                    throw new WebhookStoreException('Invalid webhook delivery record in store');
                }

                return $value->toArray();
            },
            static function (mixed $value): mixed {
                if (!is_array($value)) {
                    throw new WebhookStoreException('Invalid webhook delivery record in store');
                }

                try {
                    /** @var array<array-key, mixed> $value */
                    return WebhookDeliveryRecord::fromArray($value);
                } catch (InvalidArgumentException | WebhookException $error) {
                    throw new WebhookStoreException('Invalid webhook delivery record in store: ' . $error->getMessage(), 0, $error);
                }
            },
            $compactAfterOps,
        );
    }

    public function save(WebhookDeliveryRecord $record): void
    {
        $maxRecords = $this->maxRecords;
        $retention = $this->terminalRetentionSeconds;

        $this->log->transact(static function (array &$state) use ($record, $maxRecords, $retention): null {
            $state[$record->deliveryId] = $record;

            if ($retention !== null) {
                $cutoff = $record->updatedAt - $retention;

                foreach ($state as $id => $existing) {
                    if ($existing instanceof WebhookDeliveryRecord && $existing->terminal && $existing->updatedAt < $cutoff) {
                        unset($state[$id]);
                    }
                }
            }

            if ($maxRecords !== null && count($state) > $maxRecords) {
                $ordered = array_values(array_filter(
                    $state,
                    static fn (mixed $value): bool => $value instanceof WebhookDeliveryRecord,
                ));
                usort($ordered, static function (WebhookDeliveryRecord $a, WebhookDeliveryRecord $b): int {
                    return [$a->terminal ? 0 : 1, $a->updatedAt, $a->createdAt, $a->deliveryId]
                        <=> [$b->terminal ? 0 : 1, $b->updatedAt, $b->createdAt, $b->deliveryId];
                });

                foreach ($ordered as $candidate) {
                    if (count($state) <= $maxRecords) {
                        break;
                    }

                    unset($state[$candidate->deliveryId]);
                }
            }

            return null;
        });
    }

    public function claim(
        string $deliveryId,
        ?WebhookDeliveryRecord $candidate,
        int $now,
        int $leaseUntil,
    ): ?WebhookDeliveryRecord {
        return $this->log->transact(static function (array &$state) use ($deliveryId, $candidate, $now, $leaseUntil): ?WebhookDeliveryRecord {
            $existing = $state[$deliveryId] ?? null;

            if ($existing instanceof WebhookDeliveryRecord) {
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
                $state[$deliveryId] = $claimed;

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
            $state[$deliveryId] = $claimed;

            return $claimed;
        });
    }

    public function find(string $deliveryId): ?WebhookDeliveryRecord
    {
        $record = $this->log->get($deliveryId);

        return $record instanceof WebhookDeliveryRecord ? $record : null;
    }

    /**
     * @return list<WebhookDeliveryRecord>
     */
    public function listFailed(?int $limit = null): array
    {
        $records = [];

        foreach ($this->log->all() as $record) {
            if ($record instanceof WebhookDeliveryRecord) {
                $records[] = $record;
            }
        }

        return self::paginate(self::sorted($records), $limit);
    }

    /**
     * @return list<WebhookDeliveryRecord>
     */
    public function listDue(int $now, ?int $limit = null): array
    {
        $due = [];

        foreach ($this->log->all() as $record) {
            if ($record instanceof WebhookDeliveryRecord && $record->isDue($now)) {
                $due[] = $record;
            }
        }

        return self::paginate(self::sorted($due), $limit);
    }

    public function deleteFailed(string $deliveryId): bool
    {
        return $this->log->remove($deliveryId);
    }

    public function count(): int
    {
        return count($this->log->all());
    }

    public function compact(): void
    {
        $this->log->compact();
    }

    public function path(): string
    {
        return $this->log->path();
    }

    /**
     * @param array<array-key, mixed> $data
     * @return array<string, WebhookDeliveryRecord>
     */
    private static function decodeLegacyRecords(array $data): array
    {
        if ($data === []) {
            return [];
        }

        $version = $data['version'] ?? null;
        $rawRecords = $data['deliveries'] ?? null;

        if ($version !== self::VERSION) {
            throw new WebhookStoreException('Unsupported webhook delivery store version');
        }

        if (!is_array($rawRecords) || !array_is_list($rawRecords)) {
            throw new WebhookStoreException("Webhook delivery store 'deliveries' must be a list");
        }

        $records = [];

        foreach ($rawRecords as $rawRecord) {
            if (!is_array($rawRecord)) {
                throw new WebhookStoreException('Webhook delivery store entry must be an object');
            }

            try {
                /** @var array<array-key, mixed> $rawRecord */
                $record = WebhookDeliveryRecord::fromArray($rawRecord);
            } catch (InvalidArgumentException | WebhookException $error) {
                throw new WebhookStoreException('Invalid webhook delivery record in store: ' . $error->getMessage(), 0, $error);
            }

            if (isset($records[$record->deliveryId])) {
                throw new WebhookStoreException('Duplicate webhook delivery id in store: ' . $record->deliveryId);
            }

            $records[$record->deliveryId] = $record;
        }

        return $records;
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
