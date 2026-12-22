<?php

declare(strict_types=1);

namespace Renesans\WebSocket\Hub;

final class HubOptions
{
    public function __construct(
        public readonly int $maxRoomsPerConnection = 32,
        public readonly int $maxRoomSize = 1000,
        public readonly int $maxRooms = 10_000,
        public readonly int $maxRoomNameBytes = 128,
        public readonly int $maxParticipantIdBytes = 128,
        public readonly int $maxMetadataBytes = 8192,
        public readonly bool $presenceEvents = false,
        public readonly string $broadcastChannel = 'renesans:websocket:broadcast',
        public readonly bool $allowAnonymous = false,
    ) {
        if ($maxRoomsPerConnection < 1) {
            throw new \InvalidArgumentException('Max rooms per connection must be at least 1');
        }

        if ($maxRoomSize < 1) {
            throw new \InvalidArgumentException('Max room size must be at least 1');
        }

        if ($maxRooms < 1) {
            throw new \InvalidArgumentException('Max rooms must be at least 1');
        }

        if ($maxRoomNameBytes < 1) {
            throw new \InvalidArgumentException('Max room name bytes must be at least 1');
        }

        if ($maxParticipantIdBytes < 1) {
            throw new \InvalidArgumentException('Max participant id bytes must be at least 1');
        }

        if ($maxMetadataBytes < 1) {
            throw new \InvalidArgumentException('Max metadata bytes must be at least 1');
        }

        if ($broadcastChannel === '' || \strlen($broadcastChannel) > 256) {
            throw new \InvalidArgumentException('Broadcast channel must be a non-empty string up to 256 bytes');
        }

        if (\preg_match('/[\x00-\x1F\x7F]/', $broadcastChannel) === 1) {
            throw new \InvalidArgumentException('Broadcast channel must not contain control characters');
        }
    }
}
