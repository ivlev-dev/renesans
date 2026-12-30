<?php

declare(strict_types=1);

namespace Renesans\WebSocket\Hub;

final class InMemoryPresenceStore implements PresenceStoreInterface, PresenceLookupInterface
{
    /** @var array<string, array<string, array<string, mixed>>> */
    private array $rooms = [];

    public function join(string $room, string $participantId, array $metadata = []): void
    {
        $this->rooms[$room][$participantId] = $metadata;
    }

    public function update(string $room, string $participantId, array $metadata): void
    {
        $this->rooms[$room][$participantId] = $metadata;
    }

    public function leave(string $room, string $participantId): void
    {
        if (!isset($this->rooms[$room])) {
            return;
        }

        unset($this->rooms[$room][$participantId]);

        if ($this->rooms[$room] === []) {
            unset($this->rooms[$room]);
        }
    }

    public function snapshot(string $room): array
    {
        return $this->rooms[$room] ?? [];
    }

    public function has(string $room, string $participantId): bool
    {
        return isset($this->rooms[$room][$participantId]);
    }

    public function get(string $room, string $participantId): ?array
    {
        return $this->rooms[$room][$participantId] ?? null;
    }
}
