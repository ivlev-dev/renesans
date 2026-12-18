<?php

declare(strict_types=1);

namespace Renesans\Http\Internal;

use Renesans\Http2\Frame;

final class Http2StreamRegistry
{
    /** @var array<int, Http2Stream> */
    private array $streams = [];

    private int $lastClientStreamId = 0;

    private int $lastServerStreamId = 0;

    public function get(int $streamId): ?Http2Stream
    {
        return $this->streams[$streamId] ?? null;
    }

    public function has(int $streamId): bool
    {
        return isset($this->streams[$streamId]);
    }

    public function add(Http2Stream $stream): void
    {
        $this->streams[$stream->id] = $stream;
    }

    public function remove(Http2Stream $stream): void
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
     * @return array<int, Http2Stream>
     */
    public function all(): array
    {
        return $this->streams;
    }

    public function getLastClientStreamId(): int
    {
        return $this->lastClientStreamId;
    }

    public function advanceClientStreamId(int $streamId): void
    {
        $this->lastClientStreamId = $streamId;
    }

    public function setLastServerStreamId(int $streamId): void
    {
        $this->lastServerStreamId = $streamId;
    }

    public function nextServerStreamId(): ?int
    {
        $next = $this->lastServerStreamId === 0 ? 2 : $this->lastServerStreamId + 2;

        if ($next > Frame::MAX_STREAM_ID - 1) {
            return null;
        }

        return $next;
    }

    public function isIdleStream(int $streamId): bool
    {
        if (($streamId % 2) === 0) {
            return $streamId > $this->lastServerStreamId;
        }

        return $streamId > $this->lastClientStreamId;
    }
}
