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
    /** @var array<int, array<int, true>> */
    private array $receivedPacketNumbers;

    /** @var array<int, int> */
    private array $largestReceived;

    /** @var array<int, string|null> */
    private array $ackPayloadCache = [];

    public function __construct()
    {
        $this->receivedPacketNumbers = [
            0 => [],
            1 => [],
            2 => [],
            3 => [],
        ];
        $this->largestReceived = [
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
        if (isset($this->receivedPacketNumbers[$numberSpace][$packetNumber])) {
            return false;
        }

        $this->receivedPacketNumbers[$numberSpace][$packetNumber] = true;
        unset($this->ackPayloadCache[$level]);

        if ($packetNumber > $this->largestReceived[$numberSpace]) {
            $this->largestReceived[$numberSpace] = $packetNumber;
        }

        return true;
    }

    public function hasPackets(int $level): bool
    {
        return $this->receivedPacketNumbers[$level] !== [];
    }

    public function reset(int $level): void
    {
        $this->receivedPacketNumbers[$level] = [];
        $this->largestReceived[$level] = -1;
        unset($this->ackPayloadCache[$level]);
    }

    public function buildPayload(int $level): ?string
    {
        if (\array_key_exists($level, $this->ackPayloadCache)) {
            return $this->ackPayloadCache[$level];
        }

        $largest = $this->largestReceived[$level];

        if ($largest < 0) {
            return $this->ackPayloadCache[$level] = null;
        }

        if (\count($this->receivedPacketNumbers[$level]) === $largest + 1) {
            return $this->ackPayloadCache[$level] = "\x02"
                . VarInt::encode($largest) . "\x00\x00" . VarInt::encode($largest);
        }

        $ack = $this->buildFrame($level);

        return $this->ackPayloadCache[$level] = $ack === null ? null : FrameCodec::encode($ack);
    }

    private function buildFrame(int $level): ?AckFrame
    {
        if ($this->largestReceived[$level] < 0) {
            return null;
        }

        $packetNumbers = \array_keys($this->receivedPacketNumbers[$level]);
        \rsort($packetNumbers, \SORT_NUMERIC);
        $count = \count($packetNumbers);
        $start = $packetNumbers[0];
        $end = $start;
        $firstLargest = $start;
        $firstRange = 0;
        $ranges = [];
        $hasFirstGroup = false;
        $previousSmallest = 0;

        for ($index = 1; $index < $count; $index++) {
            $packetNumber = $packetNumbers[$index];

            if ($packetNumber === $end - 1) {
                $end = $packetNumber;

                continue;
            }

            if (!$hasFirstGroup) {
                $firstLargest = $start;
                $firstRange = $start - $end;
                $previousSmallest = $end;
                $hasFirstGroup = true;
            } else {
                $ranges[] = [
                    'gap' => $previousSmallest - $start - 2,
                    'length' => $start - $end,
                ];
                $previousSmallest = $end;
            }

            $start = $packetNumber;
            $end = $packetNumber;
        }

        if (!$hasFirstGroup) {
            $firstLargest = $start;
            $firstRange = $start - $end;
        } else {
            $ranges[] = [
                'gap' => $previousSmallest - $start - 2,
                'length' => $start - $end,
            ];
        }

        return new AckFrame($firstLargest, 0, $firstRange, $ranges);
    }
}
