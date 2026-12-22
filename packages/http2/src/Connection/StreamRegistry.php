<?php

declare(strict_types=1);

namespace Renesans\Http2\Connection;

use Countable;
use Renesans\Http2\Frame;

/**
 * Shared active stream table with role-aware stream ID / parity / idle checks.
 */
final class StreamRegistry implements Countable
{
    /** @var array<int, Stream> */
    private array $streams = [];

    private int $lastLocalStreamId = 0;

    private int $lastPeerStreamId = 0;

    public function __construct(
        private readonly Role $role = Role::Server,
    ) {
    }

    public function role(): Role
    {
        return $this->role;
    }

    public function get(int $streamId): ?Stream
    {
        return $this->streams[$streamId] ?? null;
    }

    public function has(int $streamId): bool
    {
        return isset($this->streams[$streamId]);
    }

    public function add(Stream $stream): void
    {
        $this->streams[$stream->id] = $stream;
    }

    public function remove(Stream $stream): void
    {
        if (($this->streams[$stream->id] ?? null) === $stream) {
            unset($this->streams[$stream->id]);
        }
    }

    public function removeId(int $streamId): void
    {
        unset($this->streams[$streamId]);
    }

    public function count(): int
    {
        return \count($this->streams);
    }

    public function isEmpty(): bool
    {
        return $this->streams === [];
    }

    /**
     * @return array<int, Stream>
     */
    public function all(): array
    {
        return $this->streams;
    }

    public function clear(): void
    {
        $this->streams = [];
    }

    public function activeLocalCount(): int
    {
        $count = 0;

        foreach ($this->streams as $stream) {
            if ($stream->localInitiated) {
                $count++;
            }
        }

        return $count;
    }

    public function activePeerCount(): int
    {
        $count = 0;

        foreach ($this->streams as $stream) {
            if (!$stream->localInitiated) {
                $count++;
            }
        }

        return $count;
    }

    public function getLastLocalStreamId(): int
    {
        return $this->lastLocalStreamId;
    }

    public function getLastPeerStreamId(): int
    {
        return $this->lastPeerStreamId;
    }

    public function markLocalStreamId(int $streamId): void
    {
        if ($streamId > $this->lastLocalStreamId) {
            $this->lastLocalStreamId = $streamId;
        }
    }

    public function markPeerStreamId(int $streamId): void
    {
        if ($streamId > $this->lastPeerStreamId) {
            $this->lastPeerStreamId = $streamId;
        }
    }

    public function getLastClientStreamId(): int
    {
        return $this->role->isServer() ? $this->lastPeerStreamId : $this->lastLocalStreamId;
    }

    public function getLastServerStreamId(): int
    {
        return $this->role->isServer() ? $this->lastLocalStreamId : $this->lastPeerStreamId;
    }

    public function advanceClientStreamId(int $streamId): void
    {
        if ($this->role->isServer()) {
            $this->markPeerStreamId($streamId);
        } else {
            $this->markLocalStreamId($streamId);
        }
    }

    public function setLastServerStreamId(int $streamId): void
    {
        if ($this->role->isServer()) {
            $this->markLocalStreamId($streamId);
        } else {
            $this->markPeerStreamId($streamId);
        }
    }

    public function nextServerStreamId(): ?int
    {
        if (!$this->role->isServer() || $this->role->isWebTransport()) {
            return null;
        }

        return $this->peekNextLocalStreamId();
    }

    public function peekNextLocalStreamId(): ?int
    {
        $next = $this->lastLocalStreamId === 0
            ? ($this->role->isServer() ? 2 : 1)
            : $this->lastLocalStreamId + 2;

        if ($next > Frame::MAX_STREAM_ID - 1) {
            return null;
        }

        return $next;
    }

    public function allocateLocalStreamId(): ?int
    {
        $next = $this->peekNextLocalStreamId();

        if ($next === null) {
            return null;
        }

        $this->lastLocalStreamId = $next;

        return $next;
    }

    public function isIdleStream(int $streamId): bool
    {
        if ($streamId < 1 || $streamId > Frame::MAX_STREAM_ID) {
            return true;
        }

        if ($this->role->isLocallyInitiated($streamId)) {
            return $streamId > $this->lastLocalStreamId;
        }

        return $streamId > $this->lastPeerStreamId;
    }

    public function isPreviouslyOpened(int $streamId): bool
    {
        if ($streamId < 1 || $streamId > Frame::MAX_STREAM_ID) {
            return false;
        }

        return !$this->isIdleStream($streamId);
    }

    public function isValidNewPeerStreamId(int $streamId): bool
    {
        if ($streamId < 1 || $streamId > Frame::MAX_STREAM_ID) {
            return false;
        }

        return $this->role->isPeerInitiated($streamId) && $streamId > $this->lastPeerStreamId;
    }
}
