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

    /** @var array<int, array{urgency: int, incremental: bool}> Stream ID => RFC 9218 priority. */
    private array $streamPriorities = [];

    /** @var list<array{level: int, frames: list<Frame>, sequence: int}> */
    private array $pending = [];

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

        $this->streamPriorities[$streamId] = [
            'urgency' => $urgency,
            'incremental' => $incremental,
        ];
        $this->dirty = true;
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
        $this->pending[] = [
            'level' => $level,
            'frames' => $frames,
            'sequence' => $this->nextSequence++,
        ];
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

        return $this->pending[0] ?? null;
    }

    public function dequeue(): void
    {
        \array_shift($this->pending);
    }

    public function dropLevel(int $level): void
    {
        if ($this->pending === []) {
            return;
        }

        $this->pending = \array_values(\array_filter(
            $this->pending,
            static fn (array $item): bool => $item['level'] !== $level,
        ));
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

        foreach ($this->pending as $item) {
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

        if (\count($this->pending) < 2) {
            $this->dirty = false;

            return;
        }

        $control = [];
        /** @var list<array{item: array{level: int, frames: list<Frame>, sequence: int}, urgency: int, incremental: bool, streamId: ?int, offset: ?int}> $data */
        $data = [];

        foreach ($this->pending as $item) {
            $priority = $this->pendingFramesPriority($item['frames']);

            if ($priority['control']) {
                $control[] = $item;

                continue;
            }

            $data[] = [
                'item' => $item,
                'urgency' => $priority['urgency'],
                'incremental' => $priority['incremental'],
                'streamId' => $priority['streamId'],
                'offset' => $priority['offset'],
            ];
        }

        \usort($control, static fn (array $left, array $right): int => $left['sequence'] <=> $right['sequence']);
        \usort($data, static function (array $left, array $right): int {
            $urgency = $left['urgency'] <=> $right['urgency'];

            if ($urgency !== 0) {
                return $urgency;
            }

            $incremental = ($left['incremental'] ? 1 : 0) <=> ($right['incremental'] ? 1 : 0);

            if ($incremental !== 0) {
                return $incremental;
            }

            $sequence = $left['item']['sequence'] <=> $right['item']['sequence'];

            if ($sequence !== 0) {
                return $sequence;
            }

            $streamId = ($left['streamId'] ?? \PHP_INT_MAX) <=> ($right['streamId'] ?? \PHP_INT_MAX);

            if ($streamId !== 0) {
                return $streamId;
            }

            $offset = ($left['offset'] ?? \PHP_INT_MAX) <=> ($right['offset'] ?? \PHP_INT_MAX);

            if ($offset !== 0) {
                return $offset;
            }

            return $left['item']['level'] <=> $right['item']['level'];
        });

        $ordered = $control;
        $groups = [];

        foreach ($data as $entry) {
            $groups[$entry['urgency']][] = $entry;
        }

        foreach ($groups as $entries) {
            $incremental = [];

            foreach ($entries as $entry) {
                if (!$entry['incremental']) {
                    $ordered[] = $entry['item'];

                    continue;
                }

                $incremental[] = $entry;
            }

            if ($incremental === []) {
                continue;
            }

            $buckets = [];
            $keys = [];

            foreach ($incremental as $entry) {
                $key = $entry['streamId'] !== null
                    ? 'stream:' . $entry['streamId']
                    : 'item:' . $entry['item']['sequence'];

                if (!isset($buckets[$key])) {
                    $buckets[$key] = [];
                    $keys[] = $key;
                }

                $buckets[$key][] = $entry['item'];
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

        $this->pending = $ordered;
        $this->dirty = false;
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
