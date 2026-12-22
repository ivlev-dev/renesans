<?php

declare(strict_types=1);

namespace Renesans\Quic\WebTransport\Http2\Internal;

/**
 * Bounded pending queue and fan-out for flow-control blocked events.
 *
 * @internal
 */
final class BlockedEventQueue
{
    public const int MAX_PENDING_EVENTS = 64;

    /** @var list<callable(string, int): void> */
    private array $callbacks = [];

    /** @var list<array{0: string, 1: int}> */
    private array $pending = [];

    /**
     * @param callable(string, int): void $callback Receives blocked kind and limit.
     */
    public function onBlocked(callable $callback): void
    {
        $this->callbacks[] = $callback;

        if ($this->pending !== []) {
            $events = $this->pending;
            $this->pending = [];

            foreach ($events as [$kind, $limit]) {
                $callback($kind, $limit);
            }
        }
    }

    public function emit(string $kind, int $limit): void
    {
        if ($this->callbacks === []) {
            if (\count($this->pending) >= self::MAX_PENDING_EVENTS) {
                \array_shift($this->pending);
            }

            $this->pending[] = [$kind, $limit];

            return;
        }

        foreach ($this->callbacks as $callback) {
            $callback($kind, $limit);
        }
    }

    public function clear(): void
    {
        $this->pending = [];
    }

    public function pendingCount(): int
    {
        return \count($this->pending);
    }
}
