<?php

declare(strict_types=1);

namespace Renesans\Quic\Http3\Internal;

use Renesans\Quic\Http3\Http3Priority;

/**
 * Priority map and deferred write queue for HTTP/3 streams.
 *
 * @internal
 */
final class Http3WriteScheduler
{
    private const int MAX_TRACKED_PRIORITIES = 1024;

    /** @var array<int, Http3Priority> Stream ID => local/active priority. */
    private array $streamPriorities = [];

    /** @var list<array{streamId: int, data: string, fin: bool, priority: Http3Priority, sequence: int}> */
    private array $pendingWrites = [];

    /** @var list<array{streamId: int, data: string, fin: bool, priority: Http3Priority, sequence: int}>|null */
    private ?array $orderedWrites = null;

    private bool $dirty = false;

    private int $pendingWriteSequence = 0;

    public function setPriority(int $streamId, Http3Priority $priority): void
    {
        $existing = $this->streamPriorities[$streamId] ?? null;

        if ($existing !== null
            && $existing->urgency === $priority->urgency
            && $existing->incremental === $priority->incremental) {
            return;
        }

        $this->storePriority($streamId, $priority);
        $changed = false;

        foreach ($this->pendingWrites as $index => $entry) {
            if ($entry['streamId'] !== $streamId) {
                continue;
            }

            if ($entry['priority']->urgency === $priority->urgency
                && $entry['priority']->incremental === $priority->incremental) {
                continue;
            }

            $this->pendingWrites[$index]['priority'] = $priority;
            $changed = true;
        }

        if ($changed) {
            $this->orderedWrites = null;
            $this->dirty = true;
        }
    }

    public function recordPriority(int $streamId, Http3Priority $priority): void
    {
        $this->storePriority($streamId, $priority);
    }

    public function removePriority(int $streamId): void
    {
        unset($this->streamPriorities[$streamId]);
    }

    private function storePriority(int $streamId, Http3Priority $priority): void
    {
        if (!isset($this->streamPriorities[$streamId]) && \count($this->streamPriorities) >= self::MAX_TRACKED_PRIORITIES) {
            $oldest = \array_key_first($this->streamPriorities);
            unset($this->streamPriorities[$oldest]);
        }

        $this->streamPriorities[$streamId] = $priority;
    }

    public function priority(int $streamId): Http3Priority
    {
        return $this->streamPriorities[$streamId] ?? Http3Priority::default();
    }

    public function queue(int $streamId, string $data, bool $fin): Http3Priority
    {
        $priority = $this->priority($streamId);
        $this->pendingWrites[] = [
            'streamId' => $streamId,
            'data' => $data,
            'fin' => $fin,
            'priority' => $priority,
            'sequence' => $this->pendingWriteSequence++,
        ];
        $this->orderedWrites = null;
        $this->dirty = true;

        return $priority;
    }

    /**
     * @return list<int>
     */
    public function pendingStreamIds(): array
    {
        $this->ensureOrdered();
        $ordered = $this->orderedWrites ?? [];

        return \array_map(
            static fn (array $entry): int => $entry['streamId'],
            $ordered,
        );
    }

    /**
     * @return list<array{streamId: int, data: string, fin: bool, priority: Http3Priority, sequence: int}>
     */
    public function drain(): array
    {
        $this->ensureOrdered();
        $writes = $this->orderedWrites ?? $this->pendingWrites;
        $this->pendingWrites = [];
        $this->orderedWrites = null;
        $this->dirty = false;

        return $writes;
    }

    private function ensureOrdered(): void
    {
        if (!$this->dirty && $this->orderedWrites !== null) {
            return;
        }

        $this->dirty = false;

        if ($this->pendingWrites === []) {
            $this->orderedWrites = [];

            return;
        }

        $buckets = [];

        foreach ($this->pendingWrites as $entry) {
            $key = $entry['priority']->urgency * 2 + ($entry['priority']->incremental ? 1 : 0);
            $buckets[$key][] = $entry;
        }

        $ordered = [];

        for ($key = 0; $key < 16; $key++) {
            foreach ($buckets[$key] ?? [] as $entry) {
                $ordered[] = $entry;
            }
        }

        $this->orderedWrites = $ordered;
    }
}
