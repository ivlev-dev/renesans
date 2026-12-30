<?php

declare(strict_types=1);

namespace Renesans\Webhooks;

use InvalidArgumentException;
use Renesans\Webhooks\Exception\WebhookStoreException;
use Renesans\Webhooks\Internal\JournalFile;
use Renesans\Webhooks\Internal\JournalStore;

final class JsonFileWebhookReplayStore implements WebhookReplayStoreInterface
{
    public const int DEFAULT_MAX_ENTRIES = 100000;

    public const int DEFAULT_COMPACT_AFTER_OPS = 1000;

    private const int VERSION = 1;

    private readonly JournalStore $log;

    private readonly int $maxEntries;

    public function __construct(
        string $path,
        int $maxEntries = self::DEFAULT_MAX_ENTRIES,
        int $compactAfterOps = self::DEFAULT_COMPACT_AFTER_OPS,
    ) {
        if ($maxEntries < 1) {
            throw new InvalidArgumentException('Webhook replay store maxEntries must be positive');
        }

        if ($compactAfterOps < 1) {
            throw new InvalidArgumentException('Webhook replay store compaction threshold must be positive');
        }

        $this->maxEntries = $maxEntries;
        $this->log = new JournalStore(
            new JournalFile($path),
            'replay',
            self::decodeLegacySeen(...),
            static function (mixed $value): mixed {
                if (!is_int($value)) {
                    throw new WebhookStoreException('Invalid webhook replay entry in store');
                }

                return $value;
            },
            static function (mixed $value): mixed {
                if (!is_int($value)) {
                    throw new WebhookStoreException('Invalid webhook replay entry in store');
                }

                return $value;
            },
            $compactAfterOps,
        );
    }

    public function remember(string $webhookId, int $now, int $ttlSeconds): bool
    {
        if ($webhookId === '' || str_contains($webhookId, "\0")) {
            throw new InvalidArgumentException('Webhook replay id must be a non-empty string without null bytes.');
        }

        $maxEntries = $this->maxEntries;

        return $this->log->transact(static function (array &$state) use ($webhookId, $now, $ttlSeconds, $maxEntries): bool {
            foreach ($state as $id => $expiresAt) {
                if (is_int($expiresAt) && $expiresAt <= $now) {
                    unset($state[$id]);
                }
            }

            if (isset($state[$webhookId]) && is_int($state[$webhookId]) && $state[$webhookId] > $now) {
                return false;
            }

            $state[$webhookId] = $now + max(1, $ttlSeconds);

            if (count($state) > $maxEntries) {
                $entries = [];
                foreach ($state as $id => $expiresAt) {
                    if (is_int($expiresAt)) {
                        $entries[$id] = $expiresAt;
                    }
                }
                \asort($entries, SORT_NUMERIC);

                foreach ($entries as $id => $expiresAt) {
                    if (count($state) <= $maxEntries) {
                        break;
                    }

                    unset($state[$id]);
                }
            }

            return true;
        });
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
     * @return array<string, int>
     */
    private static function decodeLegacySeen(array $data): array
    {
        if ($data === []) {
            return [];
        }

        $version = $data['version'] ?? null;
        $seen = $data['seen'] ?? null;

        if ($version !== self::VERSION) {
            throw new WebhookStoreException('Unsupported webhook replay store version');
        }

        if (!is_array($seen)) {
            throw new WebhookStoreException("Webhook replay store 'seen' must be an object");
        }

        $entries = [];

        foreach ($seen as $id => $expiresAt) {
            if (!is_string($id) || $id === '' || !is_int($expiresAt)) {
                throw new WebhookStoreException('Invalid webhook replay entry in store');
            }

            $entries[$id] = $expiresAt;
        }

        return $entries;
    }
}
