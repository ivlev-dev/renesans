<?php

declare(strict_types=1);

namespace Renesans\WebSocket\Hub;

/**
 * Room presence storage. Implementations may be backed by shared storage
 * (for example Redis) to expose presence across multiple workers.
 */
interface PresenceStoreInterface
{
    /**
     * Adds or replaces a participant in a room. Duplicate participant ids
     * must collapse into a single entry.
     *
     * @param array<string, mixed> $metadata JSON-serializable metadata
     */
    public function join(string $room, string $participantId, array $metadata = []): void;

    /**
     * Updates metadata of an existing participant. Implementations should
     * behave like join() if the participant is not present yet.
     *
     * @param array<string, mixed> $metadata
     */
    public function update(string $room, string $participantId, array $metadata): void;

    public function leave(string $room, string $participantId): void;

    /**
     * Returns an immutable snapshot of the room: participant id => metadata.
     *
     * @return array<string, array<string, mixed>>
     */
    public function snapshot(string $room): array;
}
