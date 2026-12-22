<?php

declare(strict_types=1);

namespace Renesans\Http\Internal;

use Renesans\Http2\Connection\Role;
use Renesans\Http2\Connection\StreamRegistry;

final class Http2StreamRegistry
{
    private readonly StreamRegistry $registry;

    public function __construct(?StreamRegistry $registry = null)
    {
        $this->registry = $registry ?? new StreamRegistry(Role::Server);
    }

    public function get(int $streamId): ?Http2Stream
    {
        $stream = $this->registry->get($streamId);

        return $stream instanceof Http2Stream ? $stream : null;
    }

    public function has(int $streamId): bool
    {
        return $this->registry->has($streamId);
    }

    public function add(Http2Stream $stream): void
    {
        $this->registry->add($stream);
    }

    public function remove(Http2Stream $stream): void
    {
        $this->registry->remove($stream);
    }

    public function removeId(int $streamId): void
    {
        $this->registry->removeId($streamId);
    }

    public function count(): int
    {
        return $this->registry->count();
    }

    public function isEmpty(): bool
    {
        return $this->registry->isEmpty();
    }

    /**
     * @return array<int, Http2Stream>
     */
    public function all(): array
    {
        $streams = [];

        foreach ($this->registry->all() as $id => $stream) {
            if ($stream instanceof Http2Stream) {
                $streams[$id] = $stream;
            }
        }

        return $streams;
    }

    public function getLastClientStreamId(): int
    {
        return $this->registry->getLastClientStreamId();
    }

    public function advanceClientStreamId(int $streamId): void
    {
        $this->registry->advanceClientStreamId($streamId);
    }

    public function setLastServerStreamId(int $streamId): void
    {
        $this->registry->setLastServerStreamId($streamId);
    }

    public function nextServerStreamId(): ?int
    {
        return $this->registry->nextServerStreamId();
    }

    public function isIdleStream(int $streamId): bool
    {
        return $this->registry->isIdleStream($streamId);
    }

    public function isPreviouslyOpened(int $streamId): bool
    {
        return $this->registry->isPreviouslyOpened($streamId);
    }

    public function isValidNewPeerStreamId(int $streamId): bool
    {
        return $this->registry->isValidNewPeerStreamId($streamId);
    }
}
