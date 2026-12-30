<?php

declare(strict_types=1);

namespace Renesans\WebSocket\Hub;

interface PresenceLookupInterface
{
    public function has(string $room, string $participantId): bool;

    /**
     * @return array<string, mixed>|null
     */
    public function get(string $room, string $participantId): ?array;
}
