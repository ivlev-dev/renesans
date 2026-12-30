<?php

declare(strict_types=1);

namespace Renesans\Quic\Internal;

use Renesans\Quic\Frame\AckFrame;
use Renesans\Quic\FrameCodec;
use Renesans\Quic\VarInt;

/**
 * Tracks received packet numbers per packet number space and builds ACK frames.
 *
 * @internal
 */
final class ConnectionAckState
{
    private const int MAX_TRACKED_RANGES = 256;

    /** @var array<int, list<array{start: int, end: int}>> */
    private array $receivedRanges;

    /** @var array<int, int> */
    private array $largestReceivedNumbers;

    /** @var array<int, int> */
    private array $minimumTrackedNumbers = [
        0 => -1,
        1 => -1,
        2 => -1,
        3 => -1,
    ];

    /** @var array<int, string|null> */
    private array $ackPayloadCache = [];

    public function __construct()
    {
        $this->receivedRanges = [
            0 => [],
            1 => [],
            2 => [],
            3 => [],
        ];
        $this->largestReceivedNumbers = [
            0 => -1,
            1 => -1,
            2 => -1,
            3 => -1,
        ];
    }

    /**
     * Records a received packet number. Returns false for duplicates.
     */
    public function registerReceived(int $level, int $numberSpace, int $packetNumber): bool
    {
        if ($packetNumber < 0 || $packetNumber <= $this->minimumTrackedNumbers[$numberSpace]) {
            return false;
        }

        $ranges = &$this->receivedRanges[$numberSpace];
        $count = \count($ranges);
        $low = 0;
        $high = $count;

        while ($low < $high) {
            $middle = \intdiv($low + $high, 2);

            if ($ranges[$middle]['end'] < $packetNumber) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }

        $index = $low;

        if ($index < $count && $ranges[$index]['start'] <= $packetNumber) {
            return false;
        }

        $mergeLeft = $index > 0 && $ranges[$index - 1]['end'] + 1 === $packetNumber;
        $mergeRight = $index < $count && $ranges[$index]['start'] === $packetNumber + 1;

        if ($mergeLeft && $mergeRight) {
            $ranges[$index - 1]['end'] = $ranges[$index]['end'];
            \array_splice($ranges, $index, 1);
        } elseif ($mergeLeft) {
            $ranges[$index - 1]['end'] = $packetNumber;
        } elseif ($mergeRight) {
            $ranges[$index]['start'] = $packetNumber;
        } else {
            \array_splice($ranges, $index, 0, [['start' => $packetNumber, 'end' => $packetNumber]]);
        }

        $rangeCount = \count($ranges);

        if ($rangeCount > self::MAX_TRACKED_RANGES) {
            $remove = $rangeCount - self::MAX_TRACKED_RANGES;
            $dropped = \array_slice($ranges, 0, $remove);
            $lastDropped = $dropped[\count($dropped) - 1];
            $lastDroppedEnd = $lastDropped['end'] ?? $lastDropped['start'];

            if ($lastDroppedEnd > $this->minimumTrackedNumbers[$numberSpace]) {
                $this->minimumTrackedNumbers[$numberSpace] = $lastDroppedEnd;
            }

            \array_splice($ranges, 0, $remove);
        }

        unset($this->ackPayloadCache[$level], $this->ackPayloadCache[$numberSpace]);

        if ($packetNumber > $this->largestReceivedNumbers[$numberSpace]) {
            $this->largestReceivedNumbers[$numberSpace] = $packetNumber;
        }

        return true;
    }

    public function largestReceived(int $numberSpace): int
    {
        return $this->largestReceivedNumbers[$numberSpace] ?? -1;
    }

    public function trackedRangeCount(int $level): int
    {
        return \count($this->receivedRanges[$level] ?? []);
    }

    public function hasPackets(int $level): bool
    {
        return ($this->receivedRanges[$level] ?? []) !== [];
    }

    public function reset(int $level): void
    {
        $this->receivedRanges[$level] = [];
        $this->largestReceivedNumbers[$level] = -1;
        $this->minimumTrackedNumbers[$level] = -1;
        unset($this->ackPayloadCache[$level]);
    }

    public function minimumTracked(int $numberSpace): int
    {
        return $this->minimumTrackedNumbers[$numberSpace] ?? -1;
    }

    public function buildPayload(int $level): ?string
    {
        if (\array_key_exists($level, $this->ackPayloadCache)) {
            return $this->ackPayloadCache[$level];
        }

        $largest = $this->largestReceivedNumbers[$level];

        if ($largest < 0) {
            return $this->ackPayloadCache[$level] = null;
        }

        $ranges = $this->receivedRanges[$level];

        if (\count($ranges) === 1 && $ranges[0]['start'] === 0 && $ranges[0]['end'] === $largest) {
            return $this->ackPayloadCache[$level] = "\x02"
                . VarInt::encode($largest) . "\x00\x00" . VarInt::encode($largest);
        }

        $ack = $this->buildFrame($level);

        return $this->ackPayloadCache[$level] = $ack === null ? null : FrameCodec::encode($ack);
    }

    private function buildFrame(int $level): ?AckFrame
    {
        $ranges = $this->receivedRanges[$level];
        $count = \count($ranges);

        if ($count === 0 || $this->largestReceivedNumbers[$level] < 0) {
            return null;
        }

        $last = $ranges[$count - 1];
        $firstLargest = $last['end'];
        $firstRange = $last['end'] - $last['start'];
        $previousSmallest = $last['start'];
        $ackRanges = [];

        for ($index = $count - 2; $index >= 0; $index--) {
            $range = $ranges[$index];
            $ackRanges[] = [
                'gap' => $previousSmallest - $range['end'] - 2,
                'length' => $range['end'] - $range['start'],
            ];
            $previousSmallest = $range['start'];
        }

        return new AckFrame($firstLargest, 0, $firstRange, $ackRanges);
    }
}
