<?php

declare(strict_types=1);

namespace Renesans\Quic\Internal;

use Renesans\Quic\QuicException;

final class ReassemblyBufferState
{
    private const int ERROR_PROTOCOL_VIOLATION = 0x0A;
    private const int ERROR_FLOW_CONTROL = 0x03;

    private string $buffer = '';
    private int $bufferOffset = 0;
    private int $pendingBytes = 0;

    /** @var list<array{offset: int, data: string}> */
    private array $pending = [];

    public function __construct(
        private readonly int $maxPendingChunks = 1024,
        private readonly int $maxBufferedBytes = 1_048_576,
    ) {
    }

    public function buffer(): string
    {
        return $this->buffer;
    }

    public function bufferLength(): int
    {
        return \strlen($this->buffer);
    }

    public function contiguousEnd(): int
    {
        return $this->bufferOffset + \strlen($this->buffer);
    }

    public function highestEnd(): int
    {
        $highest = $this->contiguousEnd();
        $count = \count($this->pending);

        if ($count > 0) {
            $last = $this->pending[$count - 1];
            $end = $last['offset'] + \strlen($last['data']);

            if ($end > $highest) {
                $highest = $end;
            }
        }

        return $highest;
    }

    public function size(): int
    {
        return \strlen($this->buffer) + $this->pendingBytes;
    }

    public function pendingCount(): int
    {
        return \count($this->pending);
    }

    public function clear(): void
    {
        $this->bufferOffset += \strlen($this->buffer);
        $this->buffer = '';
        $this->pending = [];
        $this->pendingBytes = 0;
    }

    public function take(int $length): string
    {
        $bufferLength = \strlen($this->buffer);

        if ($length <= 0 || $bufferLength === 0) {
            return '';
        }

        if ($length >= $bufferLength) {
            $data = $this->buffer;
            $this->buffer = '';
            $this->bufferOffset += $bufferLength;

            return $data;
        }

        $data = \substr($this->buffer, 0, $length);
        $this->buffer = \substr($this->buffer, $length);
        $this->bufferOffset += $length;

        return $data;
    }

    /**
     * @return array{appended: string, accepted: int}
     */
    public function append(
        int $offset,
        string $data,
        int $maxEnd,
        ?int $maxTotalAccepted = null,
        int $currentTotalAccepted = 0,
        int $overflowErrorCode = 0x0D,
        ?int $maxTotalBufferedBytes = null,
        int $currentTotalBufferedBytes = 0,
    ): array {
        $length = \strlen($data);

        if ($offset < 0 || $offset > \PHP_INT_MAX - $length) {
            throw new QuicException('QUIC receive buffer offset is out of range', $overflowErrorCode);
        }

        $end = $offset + $length;

        if ($end > $maxEnd) {
            throw new QuicException('QUIC receive buffer limit exceeded', $overflowErrorCode);
        }

        if ($length === 0 || $end <= $this->bufferOffset) {
            return ['appended' => '', 'accepted' => 0];
        }

        if ($offset < $this->bufferOffset) {
            $trim = $this->bufferOffset - $offset;
            $data = \substr($data, $trim);
            $offset = $this->bufferOffset;
            $length -= $trim;
            $end = $offset + $length;

            if ($length === 0) {
                return ['appended' => '', 'accepted' => 0];
            }
        }

        $bufferLength = \strlen($this->buffer);
        $bufferEnd = $this->bufferOffset + $bufferLength;
        $accepted = $length;

        if ($offset < $bufferEnd) {
            $overlap = \min($bufferEnd - $offset, $length);

            if (\substr_compare($this->buffer, $data, $offset - $this->bufferOffset, $overlap) !== 0) {
                throw new QuicException('Overlapping QUIC stream data conflicts with previously received bytes', self::ERROR_PROTOCOL_VIOLATION);
            }

            $accepted -= $overlap;

            if ($overlap >= $length) {
                return ['appended' => '', 'accepted' => 0];
            }

            $data = \substr($data, $overlap);
            $offset += $overlap;
            $length -= $overlap;
            $end = $offset + $length;
        }

        $count = \count($this->pending);
        $low = 0;
        $high = $count;

        while ($low < $high) {
            $middle = \intdiv($low + $high, 2);
            $entry = $this->pending[$middle];
            $entryEnd = $entry['offset'] + \strlen($entry['data']);

            if ($entryEnd <= $offset) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }

        $pendingOverlap = 0;
        $overlapStartIndex = $low;
        $overlapEndIndex = $low;

        for ($index = $low; $index < $count; $index++) {
            $entry = $this->pending[$index];
            $entryStart = $entry['offset'];
            $entryData = $entry['data'];
            $entryEnd = $entryStart + \strlen($entryData);

            if ($entryStart >= $end) {
                break;
            }

            $overlapStart = \max($offset, $entryStart);
            $overlapEnd = \min($end, $entryEnd);

            if ($overlapStart >= $overlapEnd) {
                continue;
            }

            if (\substr($data, $overlapStart - $offset, $overlapEnd - $overlapStart)
                !== \substr($entryData, $overlapStart - $entryStart, $overlapEnd - $overlapStart)
            ) {
                throw new QuicException('Overlapping QUIC stream data conflicts with previously received bytes', self::ERROR_PROTOCOL_VIOLATION);
            }

            $pendingOverlap += $overlapEnd - $overlapStart;
            $overlapEndIndex = $index + 1;
        }

        $accepted -= $pendingOverlap;

        if ($maxTotalAccepted !== null && $currentTotalAccepted + $accepted > $maxTotalAccepted) {
            throw new QuicException('Connection receive flow control limit exceeded', self::ERROR_FLOW_CONTROL);
        }

        if (\strlen($this->buffer) + $this->pendingBytes + $accepted > $this->maxBufferedBytes) {
            throw new QuicException('QUIC receive buffer limit exceeded', $overflowErrorCode);
        }

        if ($maxTotalBufferedBytes !== null && $currentTotalBufferedBytes + $accepted > $maxTotalBufferedBytes) {
            throw new QuicException('QUIC receive buffer limit exceeded', $overflowErrorCode);
        }

        if ($this->pending === [] && $offset === $bufferEnd) {
            $this->buffer .= $data;

            return ['appended' => $data, 'accepted' => $length];
        }

        $newPending = [];
        $newPendingBytes = 0;
        $inserted = false;

        foreach ($this->pending as $index => $entry) {
            $entryStart = $entry['offset'];
            $entryData = $entry['data'];
            $entryEnd = $entryStart + \strlen($entryData);

            if ($index >= $overlapStartIndex && $index < $overlapEndIndex) {
                if (!$inserted) {
                    if ($entryStart >= $offset) {
                        $newPending[] = ['offset' => $offset, 'data' => $data];
                        $newPendingBytes += \strlen($data);
                        $inserted = true;
                    } else {
                        $newPending[] = ['offset' => $entryStart, 'data' => \substr($entryData, 0, $offset - $entryStart)];
                        $newPendingBytes += $offset - $entryStart;
                        $newPending[] = ['offset' => $offset, 'data' => $data];
                        $newPendingBytes += \strlen($data);
                        $inserted = true;
                    }
                }

                if ($entryEnd > $end) {
                    $newPending[] = ['offset' => $end, 'data' => \substr($entryData, $end - $entryStart)];
                    $newPendingBytes += $entryEnd - $end;
                }

                continue;
            }

            if (!$inserted && $entryStart > $offset) {
                $newPending[] = ['offset' => $offset, 'data' => $data];
                $newPendingBytes += \strlen($data);
                $inserted = true;
            }

            $newPending[] = $entry;
            $newPendingBytes += \strlen($entryData);
        }

        if (!$inserted) {
            $newPending[] = ['offset' => $offset, 'data' => $data];
            $newPendingBytes += \strlen($data);
        }

        if (\count($newPending) > $this->maxPendingChunks) {
            throw new QuicException('Too many pending QUIC receive fragments', $overflowErrorCode);
        }

        $this->pending = $newPending;
        $this->pendingBytes = $newPendingBytes;

        $appended = '';
        $bufferEnd = $this->bufferOffset + \strlen($this->buffer);
        $consumedCount = 0;
        $remainingPendingBytes = $this->pendingBytes;

        while ($consumedCount < \count($this->pending)) {
            $entry = $this->pending[$consumedCount];

            if ($entry['offset'] > $bufferEnd) {
                break;
            }

            $entryData = $entry['data'];
            $entryLength = \strlen($entryData);
            $remainingPendingBytes -= $entryLength;

            if ($entry['offset'] < $bufferEnd) {
                $overlap = $bufferEnd - $entry['offset'];

                if ($overlap >= $entryLength) {
                    $consumedCount++;

                    continue;
                }

                $piece = \substr($entryData, $overlap);
            } else {
                $piece = $entryData;
            }

            $this->buffer .= $piece;
            $appended .= $piece;
            $bufferEnd += \strlen($piece);
            $consumedCount++;
        }

        if ($consumedCount > 0) {
            $this->pending = \array_slice($this->pending, $consumedCount);
        }

        $this->pendingBytes = \max(0, $remainingPendingBytes);

        return ['appended' => $appended, 'accepted' => $accepted];
    }
}
