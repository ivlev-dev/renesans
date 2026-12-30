<?php

declare(strict_types=1);

namespace Renesans\Quic\Http3;

/**
 * Incremental capsule decoder for a WebTransport session stream.
 *
 * Handles partial and coalesced capsules and bounds the buffered amount of
 * data declared by an untrusted peer. A single push may contain any number of
 * complete capsules; only the incomplete trailing capsule is retained.
 */
final class CapsuleDecoder
{
    /** @var array<int, string> */
    private array $chunks = [];

    private int $chunkHead = 0;

    private int $chunkOffset = 0;

    private int $bufferedLength = 0;

    public function __construct(
        private readonly int $maxCapsuleSize = CapsuleCodec::MAX_CAPSULE_SIZE,
    ) {
        if ($maxCapsuleSize < 0) {
            throw new Http3Exception('Capsule size limit must not be negative');
        }
    }

    public function maxCapsuleSize(): int
    {
        return $this->maxCapsuleSize;
    }

    /**
     * @return list<Capsule>
     */
    public function push(string $data): array
    {
        if ($data === '' && $this->bufferedLength === 0) {
            return [];
        }

        $this->appendData($data);
        $capsules = [];
        $bytes = 0;

        try {
            while (($capsule = $this->nextCapsule($bytes)) !== null) {
                $capsules[] = $capsule;
            }

            if ($this->bufferedLength > $this->maxCapsuleSize + CapsuleCodec::MAX_HEADER_SIZE) {
                throw new Http3Exception('Capsule buffer exceeds maximum allowed size');
            }
        } catch (Http3Exception $exception) {
            $this->clear();

            throw $exception;
        }

        return $capsules;
    }

    /**
     * Decodes all complete capsules and returns each capsule together with the
     * number of raw transport bytes it occupied (type + length + value).
     *
     * @return list<array{capsule: Capsule, bytes: int}>
     */
    public function pushDetailed(string $data): array
    {
        if ($data === '' && $this->bufferedLength === 0) {
            return [];
        }

        $this->appendData($data);
        $capsules = [];
        $bytes = 0;

        try {
            while (($capsule = $this->nextCapsule($bytes)) !== null) {
                $capsules[] = [
                    'capsule' => $capsule,
                    'bytes' => $bytes,
                ];
            }

            if ($this->bufferedLength > $this->maxCapsuleSize + CapsuleCodec::MAX_HEADER_SIZE) {
                throw new Http3Exception('Capsule buffer exceeds maximum allowed size');
            }
        } catch (Http3Exception $exception) {
            $this->clear();

            throw $exception;
        }

        return $capsules;
    }

    public function bufferedBytes(): int
    {
        return $this->bufferedLength;
    }

    public function reset(): void
    {
        $this->clear();
    }

    private function appendData(string $data): void
    {
        if ($data === '') {
            return;
        }

        $this->chunks[] = $data;
        $this->bufferedLength += \strlen($data);
    }

    private function clear(): void
    {
        $this->chunks = [];
        $this->chunkHead = 0;
        $this->chunkOffset = 0;
        $this->bufferedLength = 0;
    }

    private function nextCapsule(int &$bytes): ?Capsule
    {
        $bytes = 0;

        if ($this->bufferedLength === 0) {
            return null;
        }

        $index = $this->chunkHead;
        $offset = $this->chunkOffset;
        $consumed = 0;
        $type = 0;
        $valueLength = 0;

        if (!$this->readVarIntCursor($index, $offset, $consumed, $type)) {
            return null;
        }

        if (!$this->readVarIntCursor($index, $offset, $consumed, $valueLength)) {
            return null;
        }

        if ($valueLength > $this->maxCapsuleSize) {
            throw new Http3Exception('Capsule length exceeds maximum allowed size');
        }

        $total = $consumed + $valueLength;

        if ($total > $this->bufferedLength) {
            return null;
        }

        $value = $this->valueAtCursor($index, $offset, $valueLength);
        $this->consumeBytes($total);
        $bytes = $total;

        return new Capsule($type, $value);
    }

    private function readVarIntCursor(int &$index, int &$offset, int &$consumed, int &$value): bool
    {
        $first = $this->readByteCursor($index, $offset);

        if ($first === null) {
            return false;
        }

        $consumed++;
        $width = 1 << ($first >> 6);

        if ($width > 8) {
            $width = 8;
        }

        $value = $first & 0x3F;

        for ($byteIndex = 1; $byteIndex < $width; $byteIndex++) {
            $byte = $this->readByteCursor($index, $offset);

            if ($byte === null) {
                return false;
            }

            $consumed++;
            $value = ($value << 8) | $byte;
        }

        return true;
    }

    private function readByteCursor(int &$index, int &$offset): ?int
    {
        if (!isset($this->chunks[$index])) {
            return null;
        }

        $chunk = $this->chunks[$index];
        $byte = \ord($chunk[$offset]);
        $offset++;

        if ($offset >= \strlen($chunk)) {
            $index++;
            $offset = 0;
        }

        return $byte;
    }

    private function valueAtCursor(int $index, int $offset, int $length): string
    {
        if ($length === 0) {
            return '';
        }

        $chunk = $this->chunks[$index];
        $available = \strlen($chunk) - $offset;

        if ($available >= $length) {
            return \substr($chunk, $offset, $length);
        }

        $parts = [];
        $remaining = $length;

        while ($remaining > 0) {
            $chunk = $this->chunks[$index];
            $chunkLength = \strlen($chunk);
            $available = $chunkLength - $offset;
            $take = $remaining < $available ? $remaining : $available;
            $parts[] = $take === $available && $offset === 0
                ? $chunk
                : \substr($chunk, $offset, $take);
            $remaining -= $take;
            $offset += $take;

            if ($offset >= $chunkLength) {
                $index++;
                $offset = 0;
            }
        }

        return \count($parts) === 1 ? $parts[0] : \implode('', $parts);
    }

    private function consumeBytes(int $count): void
    {
        $this->bufferedLength -= $count;

        while ($count > 0) {
            $chunkLength = \strlen($this->chunks[$this->chunkHead]);
            $available = $chunkLength - $this->chunkOffset;

            if ($count >= $available) {
                $count -= $available;
                unset($this->chunks[$this->chunkHead]);
                $this->chunkHead++;
                $this->chunkOffset = 0;

                continue;
            }

            $this->chunkOffset += $count;
            $count = 0;
        }

        if ($this->chunkHead > 0) {
            if (!isset($this->chunks[$this->chunkHead])) {
                $this->chunks = [];
                $this->chunkHead = 0;
                $this->chunkOffset = 0;
            } elseif ($this->chunkHead >= 64) {
                $this->chunks = \array_values($this->chunks);
                $this->chunkHead = 0;
            }
        }
    }
}
