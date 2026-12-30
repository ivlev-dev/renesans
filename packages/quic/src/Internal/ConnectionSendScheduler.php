<?php

declare(strict_types=1);

namespace Renesans\Quic\Internal;

use Renesans\Quic\Frame\DatagramFrame;
use Renesans\Quic\Frame\Frame;
use Renesans\Quic\Frame\StreamFrame;
use Renesans\Quic\QuicException;

/**
 * Priority-ordered pending packet scheduler for a QUIC connection.
 *
 * Control frames are always queued first, then application data ordered by
 * RFC 9218 urgency, non-incremental before incremental, FIFO within a group.
 *
 * @internal
 */
final class ConnectionSendScheduler
{
    public const int DEFAULT_STREAM_URGENCY = 3;
    public const int MAX_STREAM_URGENCY = 7;
    private const int MAX_TRACKED_PRIORITIES = 1024;

    /** @var array<int, array{urgency: int, incremental: bool}> Stream ID => RFC 9218 priority. */
    private array $streamPriorities = [];

    /** @var array<int, array{level: int, frames: list<Frame>, sequence: int}> */
    private array $pending = [];

    /** @var array<int, array{control: bool, urgency: int, incremental: bool, streamId: ?int, offset: ?int}> */
    private array $metadata = [];

    /** @var list<int> */
    private array $ordered = [];

    private int $orderedOffset = 0;

    private int $nextSequence = 0;

    private bool $dirty = false;

    public function setPriority(
        int $streamId,
        int $urgency = self::DEFAULT_STREAM_URGENCY,
        bool $incremental = false,
    ): void {
        if ($streamId < 0) {
            throw new QuicException('QUIC stream ID must not be negative');
        }

        if ($urgency < 0 || $urgency > self::MAX_STREAM_URGENCY) {
            throw new QuicException('QUIC stream urgency must be between 0 and 7');
        }

        $existing = $this->streamPriorities[$streamId] ?? null;
        $previousUrgency = $existing['urgency'] ?? self::DEFAULT_STREAM_URGENCY;
        $previousIncremental = $existing['incremental'] ?? false;
        $metadataChanged = false;

        if ($existing === null || $previousUrgency !== $urgency || $previousIncremental !== $incremental) {
            if (!isset($this->streamPriorities[$streamId]) && \count($this->streamPriorities) >= self::MAX_TRACKED_PRIORITIES) {
                $oldest = \array_key_first($this->streamPriorities);
                unset($this->streamPriorities[$oldest]);
                $metadataChanged = $this->refreshPendingStreamMetadata($oldest);
            }

            $this->streamPriorities[$streamId] = [
                'urgency' => $urgency,
                'incremental' => $incremental,
            ];
        }

        if ($previousUrgency === $urgency && $previousIncremental === $incremental) {
            if ($metadataChanged) {
                $this->dirty = true;
            }

            return;
        }

        $this->refreshPendingStreamMetadata($streamId);
        $this->dirty = true;
    }

    private function refreshPendingStreamMetadata(int $streamId): bool
    {
        $changed = false;

        foreach ($this->pending as $sequence => $item) {
            foreach ($item['frames'] as $frame) {
                if ($frame instanceof StreamFrame && $frame->streamId === $streamId) {
                    $priority = $this->pendingFramesPriority($item['frames']);

                    if ($this->metadata[$sequence] !== $priority) {
                        $this->metadata[$sequence] = $priority;
                        $changed = true;
                    }

                    break;
                }
            }
        }

        return $changed;
    }

    /**
     * @return array{urgency: int, incremental: bool}
     */
    public function priority(int $streamId): array
    {
        if ($streamId < 0) {
            throw new QuicException('QUIC stream ID must not be negative');
        }

        return $this->streamPriorities[$streamId] ?? [
            'urgency' => self::DEFAULT_STREAM_URGENCY,
            'incremental' => false,
        ];
    }

    /**
     * @param list<Frame> $frames
     */
    public function enqueue(int $level, array $frames): void
    {
        $sequence = $this->nextSequence++;
        $this->pending[$sequence] = [
            'level' => $level,
            'frames' => $frames,
            'sequence' => $sequence,
        ];
        $this->metadata[$sequence] = $this->pendingFramesPriority($frames);
        $this->dirty = true;
    }

    public function count(): int
    {
        return \count($this->pending);
    }

    public function isEmpty(): bool
    {
        return $this->pending === [];
    }

    /**
     * @return array{level: int, frames: list<Frame>, sequence: int}|null
     */
    public function peek(): ?array
    {
        $this->ensureOrdered();

        if (!isset($this->ordered[$this->orderedOffset])) {
            return null;
        }

        return $this->pending[$this->ordered[$this->orderedOffset]] ?? null;
    }

    public function dequeue(): void
    {
        $this->ensureOrdered();

        if (!isset($this->ordered[$this->orderedOffset])) {
            return;
        }

        $sequence = $this->ordered[$this->orderedOffset];
        unset($this->pending[$sequence], $this->metadata[$sequence]);
        $this->orderedOffset++;

        if ($this->orderedOffset >= \count($this->ordered)) {
            $this->ordered = [];
            $this->orderedOffset = 0;
        }
    }

    public function dropLevel(int $level): void
    {
        if ($this->pending === []) {
            return;
        }

        $removed = false;

        foreach ($this->pending as $sequence => $item) {
            if ($item['level'] === $level) {
                unset($this->pending[$sequence], $this->metadata[$sequence]);
                $removed = true;
            }
        }

        if (!$removed) {
            return;
        }

        $this->ordered = [];
        $this->orderedOffset = 0;
        $this->dirty = true;
    }

    /**
     * Stream IDs in the order their queued STREAM frames will be sent.
     *
     * Control-frame entries are not represented by a stream ID and are omitted.
     *
     * @return list<int>
     */
    public function pendingStreamOrder(): array
    {
        $this->ensureOrdered();
        $order = [];
        $orderedCount = \count($this->ordered);

        for ($index = $this->orderedOffset; $index < $orderedCount; $index++) {
            $item = $this->pending[$this->ordered[$index]] ?? null;

            if ($item === null) {
                continue;
            }

            foreach ($item['frames'] as $frame) {
                if ($frame instanceof StreamFrame) {
                    $order[] = $frame->streamId;
                    break;
                }
            }
        }

        return $order;
    }

    /**
     * Rebuilds the pending queue in scheduler order when priorities or membership changed.
     *
     * Control frames form the first group, then data groups ordered by urgency,
     * non-incremental before incremental, and FIFO sequence inside each group.
     * Incremental groups of equal urgency are interleaved round-robin by stream
     * while preserving per-stream FIFO order, avoiding one incremental stream
     * monopolizing the congestion window.
     */
    private function ensureOrdered(): void
    {
        if (!$this->dirty) {
            return;
        }

        $this->dirty = false;
        $this->ordered = [];
        $this->orderedOffset = 0;

        if ($this->pending === []) {
            return;
        }

        $control = [];
        /** @var array<int, array{0: list<int>, 1: list<int>}> $groups */
        $groups = [];

        foreach ($this->pending as $sequence => $item) {
            $metadata = $this->metadata[$sequence];

            if ($metadata['control']) {
                $control[] = $sequence;

                continue;
            }

            $groups[$metadata['urgency']][$metadata['incremental'] ? 1 : 0][] = $sequence;
        }

        $ordered = $control;

        for ($urgency = 0; $urgency <= self::MAX_STREAM_URGENCY; $urgency++) {
            if (!isset($groups[$urgency])) {
                continue;
            }

            foreach ($groups[$urgency][0] ?? [] as $sequence) {
                $ordered[] = $sequence;
            }

            $incremental = $groups[$urgency][1] ?? [];

            if ($incremental === []) {
                continue;
            }

            $buckets = [];
            $keys = [];

            foreach ($incremental as $sequence) {
                $streamId = $this->metadata[$sequence]['streamId'];
                $key = $streamId !== null
                    ? 'stream:' . $streamId
                    : 'item:' . $sequence;

                if (!isset($buckets[$key])) {
                    $buckets[$key] = [];
                    $keys[] = $key;
                }

                $buckets[$key][] = $sequence;
            }

            $positions = [];

            foreach ($keys as $key) {
                $positions[$key] = 0;
            }

            $remaining = \count($incremental);

            while ($remaining > 0) {
                foreach ($keys as $key) {
                    $position = $positions[$key];

                    if (!isset($buckets[$key][$position])) {
                        continue;
                    }

                    $ordered[] = $buckets[$key][$position];
                    $positions[$key] = $position + 1;
                    $remaining--;
                }
            }
        }

        $this->ordered = $ordered;
    }

    /**
     * @param list<Frame> $frames
     * @return array{control: bool, urgency: int, incremental: bool, streamId: ?int, offset: ?int}
     */
    private function pendingFramesPriority(array $frames): array
    {
        $control = false;
        $urgency = null;
        $incremental = false;
        $streamId = null;
        $offset = null;
        $multipleStreams = false;

        foreach ($frames as $frame) {
            if ($frame instanceof StreamFrame) {
                $priority = $this->streamPriorities[$frame->streamId] ?? [
                    'urgency' => self::DEFAULT_STREAM_URGENCY,
                    'incremental' => false,
                ];

                if ($urgency === null
                    || $priority['urgency'] < $urgency
                    || ($priority['urgency'] === $urgency && $incremental && !$priority['incremental'])) {
                    $urgency = $priority['urgency'];
                    $incremental = $priority['incremental'];
                }

                if ($offset === null || $frame->offset < $offset) {
                    $offset = $frame->offset;
                }

                if ($streamId === null) {
                    $streamId = $frame->streamId;
                } elseif ($streamId !== $frame->streamId) {
                    $multipleStreams = true;
                }

                continue;
            }

            if ($frame instanceof DatagramFrame) {
                if ($urgency === null) {
                    $urgency = self::DEFAULT_STREAM_URGENCY;
                    $incremental = true;
                }

                continue;
            }

            $control = true;
        }

        if ($control) {
            return [
                'control' => true,
                'urgency' => -1,
                'incremental' => false,
                'streamId' => null,
                'offset' => null,
            ];
        }

        return [
            'control' => false,
            'urgency' => $urgency ?? self::DEFAULT_STREAM_URGENCY,
            'incremental' => $incremental,
            'streamId' => $multipleStreams ? null : $streamId,
            'offset' => $multipleStreams ? null : $offset,
        ];
    }
}
