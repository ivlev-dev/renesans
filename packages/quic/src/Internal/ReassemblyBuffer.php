<?php

declare(strict_types=1);

namespace Renesans\Quic\Internal;

use Renesans\Quic\QuicException;

/**
 * Appends potentially out-of-order or overlapping chunks to a byte stream buffer.
 *
 * Overlapping regions are accepted only when they are byte-identical to the
 * data already received (RFC 9000 Section 4.5); any conflict raises a
 * protocol violation so the connection can be closed with PROTOCOL_VIOLATION.
 *
 * @internal
 */
final class ReassemblyBuffer
{
    public const string CONFLICT_MESSAGE = 'Overlapping QUIC stream data conflicts with previously received bytes';
    public const int DEFAULT_MAX_BYTES = 1_048_576;
    public const int DEFAULT_MAX_PENDING_CHUNKS = 1024;
    private const int ERROR_CRYPTO_BUFFER_EXCEEDED = 0x0D;

    /**
     * @param array<int, string> $pending
     */
    public static function append(
        string &$buffer,
        array &$pending,
        int $offset,
        string $data,
        int $maxBytes = self::DEFAULT_MAX_BYTES,
        int $maxPendingChunks = self::DEFAULT_MAX_PENDING_CHUNKS,
    ): string {
        if ($data === '') {
            return '';
        }

        $dataLength = \strlen($data);

        if ($offset < 0 || $offset > \PHP_INT_MAX - $dataLength || $offset + $dataLength > $maxBytes) {
            throw new QuicException('QUIC receive buffer limit exceeded', self::ERROR_CRYPTO_BUFFER_EXCEEDED);
        }

        if (\count($pending) >= $maxPendingChunks) {
            throw new QuicException('Too many pending QUIC receive fragments', self::ERROR_CRYPTO_BUFFER_EXCEEDED);
        }

        $currentLength = \strlen($buffer);

        if ($offset < $currentLength) {
            $overlap = \min($currentLength - $offset, \strlen($data));

            if (\substr_compare($buffer, $data, $offset, $overlap) !== 0) {
                throw new QuicException(self::CONFLICT_MESSAGE);
            }

            if ($overlap >= \strlen($data)) {
                return '';
            }

            $data = \substr($data, $overlap);
            $offset = $currentLength;
        }

        self::insertPending($pending, $offset, $data);

        $appended = '';
        $bufferLength = \strlen($buffer);

        while (isset($pending[$bufferLength])) {
            $next = $pending[$bufferLength];
            unset($pending[$bufferLength]);
            $buffer .= $next;
            $appended .= $next;
            $bufferLength += \strlen($next);
        }

        return $appended;
    }

    /**
     * @param array<int, string> $pending
     */
    private static function insertPending(array &$pending, int $offset, string $data): void
    {
        $end = $offset + \strlen($data);

        foreach ($pending as $pendingOffset => $pendingData) {
            $pendingEnd = $pendingOffset + \strlen($pendingData);
            $overlapStart = \max($offset, $pendingOffset);
            $overlapEnd = \min($end, $pendingEnd);

            if ($overlapStart >= $overlapEnd) {
                continue;
            }

            if (\substr($data, $overlapStart - $offset, $overlapEnd - $overlapStart)
                !== \substr($pendingData, $overlapStart - $pendingOffset, $overlapEnd - $overlapStart)
            ) {
                throw new QuicException(self::CONFLICT_MESSAGE);
            }
        }

        foreach ($pending as $pendingOffset => $pendingData) {
            $pendingEnd = $pendingOffset + \strlen($pendingData);

            if ($pendingEnd <= $offset || $pendingOffset >= $end) {
                continue;
            }

            if ($pendingOffset <= $offset && $pendingEnd >= $end) {
                return;
            }

            if ($pendingOffset >= $offset && $pendingEnd <= $end) {
                unset($pending[$pendingOffset]);
                continue;
            }

            if ($pendingOffset < $offset) {
                $pending[$pendingOffset] = \substr($pendingData, 0, $offset - $pendingOffset);
                continue;
            }

            unset($pending[$pendingOffset]);
            $pending[$end] = \substr($pendingData, $end - $pendingOffset);
        }

        $pending[$offset] = $data;
    }
}
