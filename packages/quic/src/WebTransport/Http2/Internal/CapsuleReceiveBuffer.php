<?php

declare(strict_types=1);

namespace Renesans\Quic\WebTransport\Http2\Internal;

use Renesans\Quic\Http3\Capsule;
use Renesans\Quic\Http3\CapsuleDecoder;

/**
 * Incremental capsule decoder with HTTP/2 stream-credit accounting for
 * partially buffered capsules.
 *
 * @internal
 */
final class CapsuleReceiveBuffer
{
    public const int MAX_UNCREDITED_BYTES = 4096;

    private readonly CapsuleDecoder $decoder;

    private int $uncreditedBytes = 0;

    public function __construct(?CapsuleDecoder $decoder = null)
    {
        $this->decoder = $decoder ?? new CapsuleDecoder();
    }

    /**
     * @param callable(Capsule, int): bool $processCapsule Returns true when consumed synchronously.
     * @param callable(): bool $isClosed
     * @param callable(int): void $releaseCredit
     */
    public function receive(string $data, callable $processCapsule, callable $isClosed, callable $releaseCredit): int
    {
        $dataLength = \strlen($data);

        if ($dataLength === 0) {
            return 0;
        }

        $oldBuffered = $this->decoder->bufferedBytes();
        $oldUncredited = \min($this->uncreditedBytes, $oldBuffered);

        $entries = $this->decoder->pushDetailed($data);

        $position = 0;
        $consumedCurrent = 0;
        $releaseOld = 0;

        foreach ($entries as $entry) {
            $length = $entry['bytes'];
            $start = $position;
            $end = $start + $length;
            $position = $end;
            $uncreditedOld = \max(0, \min($end, $oldUncredited) - $start);
            $oldPart = \max(0, \min($end, $oldBuffered) - $start);
            $currentPart = $length - $oldPart;
            $uncreditedBytes = $uncreditedOld + $currentPart;

            $consumedSynchronously = $processCapsule($entry['capsule'], $uncreditedBytes);

            if ($consumedSynchronously) {
                $consumedCurrent += $currentPart;
                $releaseOld += $uncreditedOld;
            }

            if ($isClosed()) {
                break;
            }
        }

        if ($isClosed()) {
            $this->uncreditedBytes = 0;

            return \max(0, $dataLength - ($position > $oldBuffered ? $position - $oldBuffered : 0));
        }

        $decodedCurrent = $position > $oldBuffered ? $position - $oldBuffered : 0;
        $leftoverCurrent = \max(0, $dataLength - $decodedCurrent);
        $newBuffered = $this->decoder->bufferedBytes();
        $newUncredited = \min($newBuffered, self::MAX_UNCREDITED_BYTES);
        $oldLeftoverUncredited = $entries === [] ? $oldUncredited : 0;
        $additionalWithheldCurrent = \max(0, $newUncredited - $oldLeftoverUncredited);

        if ($additionalWithheldCurrent > $leftoverCurrent) {
            $additionalWithheldCurrent = $leftoverCurrent;
        }

        $consumedCurrent += $leftoverCurrent - $additionalWithheldCurrent;
        $this->uncreditedBytes = $newUncredited;

        if ($releaseOld > 0) {
            $releaseCredit($releaseOld);
        }

        return \min($dataLength, $consumedCurrent);
    }

    public function bufferedBytes(): int
    {
        return $this->decoder->bufferedBytes();
    }

    public function uncreditedBytes(): int
    {
        return $this->uncreditedBytes;
    }

    public function reset(): void
    {
        $this->decoder->reset();
        $this->uncreditedBytes = 0;
    }
}
