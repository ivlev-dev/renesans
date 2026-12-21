<?php

declare(strict_types=1);

namespace Renesans\Webhooks;

use InvalidArgumentException;
use Renesans\Webhooks\Exception\WebhookStoreException;
use Renesans\Webhooks\Internal\AtomicJsonFile;

final class JsonFileWebhookDeliveryStore implements WebhookDeliveryStoreInterface
{
    private const int VERSION = 1;

    private readonly AtomicJsonFile $file;

    public function __construct(string $path)
    {
        $this->file = new AtomicJsonFile($path);
    }

    public function save(WebhookDeliveryRecord $record): void
    {
        $this->file->update(static function (array $data) use ($record): array {
            $records = self::decodeRecords($data);
            $records[$record->deliveryId] = $record;

            return ['data' => self::encodeRecords($records), 'result' => null];
        });
    }

    public function find(string $deliveryId): ?WebhookDeliveryRecord
    {
        return self::decodeRecords($this->file->read())[$deliveryId] ?? null;
    }

    /**
     * @return list<WebhookDeliveryRecord>
     */
    public function listFailed(?int $limit = null): array
    {
        return self::paginate(self::sorted(array_values(self::decodeRecords($this->file->read()))), $limit);
    }

    /**
     * @return list<WebhookDeliveryRecord>
     */
    public function listDue(int $now, ?int $limit = null): array
    {
        $due = [];

        foreach (self::decodeRecords($this->file->read()) as $record) {
            if ($record->isDue($now)) {
                $due[] = $record;
            }
        }

        return self::paginate(self::sorted($due), $limit);
    }

    public function deleteFailed(string $deliveryId): bool
    {
        $result = $this->file->update(static function (array $data) use ($deliveryId): array {
            $records = self::decodeRecords($data);

            if (!isset($records[$deliveryId])) {
                return ['data' => self::encodeRecords($records), 'result' => false];
            }

            unset($records[$deliveryId]);

            return ['data' => self::encodeRecords($records), 'result' => true];
        });

        return $result === true;
    }

    public function count(): int
    {
        return count(self::decodeRecords($this->file->read()));
    }

    public function path(): string
    {
        return $this->file->path();
    }

    /**
     * @param array<array-key, mixed> $data
     * @return array<string, WebhookDeliveryRecord>
     */
    private static function decodeRecords(array $data): array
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
            } catch (InvalidArgumentException $error) {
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
     * @param array<string, WebhookDeliveryRecord> $records
     * @return array<string, mixed>
     */
    private static function encodeRecords(array $records): array
    {
        ksort($records, SORT_STRING);

        $list = [];

        foreach ($records as $record) {
            $list[] = $record->toArray();
        }

        return ['version' => self::VERSION, 'deliveries' => $list];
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
