<?php

declare(strict_types=1);

namespace Renesans\Quic\Http3;

/**
 * Stateful QPACK encoder with dynamic table, encoder stream instructions and
 * decoder stream acknowledgements (RFC 9204).
 */
final class QPackEncoder
{
    private const int MAX_DECODER_STREAM_BUFFER = 65_536;

    private const array SENSITIVE_HEADERS = [
        'authorization' => true,
        'proxy-authorization' => true,
        'cookie' => true,
        'set-cookie' => true,
    ];

    private QPackDynamicTable $table;

    private int $maxTableCapacity;

    private int $maxBlockedStreams;

    private bool $huffman;

    private int $knownReceivedCount = 0;

    private string $encoderInstructions = '';

    private string $decoderStreamBuffer = '';

    /** @var array<int, int> Stream ID => required insert count of a blocked section. */
    private array $blockedStreams = [];

    /** @var array<int, array<int, true>> Stream ID => referenced absolute indices awaiting section acknowledgment. */
    private array $outstandingReferences = [];

    /** @var array<int, int> Absolute index => count of streams with an outstanding reference. */
    private array $outstandingReferenceCounts = [];

    private int $syntheticStreamId = 0;

    private int $outstandingReferenceStreams = 0;

    public function __construct(
        int $maxTableCapacity = 0,
        bool $huffman = true,
        int $maxBlockedStreams = 0,
    ) {
        if ($maxTableCapacity < 0) {
            throw new Http3Exception('QPACK max table capacity must not be negative');
        }

        if ($maxBlockedStreams < 0) {
            throw new Http3Exception('QPACK max blocked streams must not be negative');
        }

        $this->maxTableCapacity = $maxTableCapacity;
        $this->huffman = $huffman;
        $this->maxBlockedStreams = $maxBlockedStreams;
        $this->table = new QPackDynamicTable(0);

        if ($maxTableCapacity > 0) {
            $this->setTableCapacity($maxTableCapacity);
        }
    }

    public function table(): QPackDynamicTable
    {
        return $this->table;
    }

    public function maxTableCapacity(): int
    {
        return $this->maxTableCapacity;
    }

    public function tableCapacity(): int
    {
        return $this->table->capacity();
    }

    public function setMaxTableCapacity(int $maxTableCapacity): void
    {
        if ($maxTableCapacity < 0) {
            throw new Http3Exception('QPACK max table capacity must not be negative');
        }

        $oldMax = $this->maxTableCapacity;
        $this->maxTableCapacity = $maxTableCapacity;

        if ($this->table->capacity() > $maxTableCapacity) {
            $this->setTableCapacity($maxTableCapacity);
        } elseif ($maxTableCapacity > $oldMax && $this->table->capacity() === $oldMax) {
            $this->setTableCapacity($maxTableCapacity);
        }
    }

    public function setTableCapacity(int $capacity): void
    {
        if ($capacity < 0 || $capacity > $this->maxTableCapacity) {
            throw new Http3Exception('QPACK dynamic table capacity exceeds negotiated maximum');
        }

        if ($this->table->capacity() === $capacity) {
            return;
        }

        $this->table->setCapacity($capacity);
        $this->encoderInstructions .= QPack::encodeInt($capacity, 5, 0x20);
    }

    public function knownReceivedCount(): int
    {
        return $this->knownReceivedCount;
    }

    public function blockedStreamCount(): int
    {
        return \count($this->blockedStreams);
    }

    public function isStreamBlocked(int $streamId): bool
    {
        return isset($this->blockedStreams[$streamId]);
    }

    public function hasPendingEncoderInstructions(): bool
    {
        return $this->encoderInstructions !== '';
    }

    public function takeEncoderInstructions(): string
    {
        $instructions = $this->encoderInstructions;
        $this->encoderInstructions = '';

        return $instructions;
    }

    /**
     * @param list<array{0: string, 1: string}> $headers
     */
    public function encode(array $headers, ?int $streamId = null): string
    {
        $canBlock = $streamId !== null && isset($this->blockedStreams[$streamId])
            || \count($this->blockedStreams) < $this->maxBlockedStreams;
        $hasDynamicReference = false;
        $referencedMaxAbs = -1;
        /** @var array<int, true> $referencedAbs */
        $referencedAbs = [];
        /** @var list<string|int|array{0: int, 1: string, 2: int}> $parts */
        $parts = [];

        foreach ($headers as $header) {
            $name = $header[0];
            $value = $header[1];
            $sensitive = self::isSensitive($name);

            $staticIndex = QPack::staticIndex($name, $value);

            if ($staticIndex !== null) {
                $parts[] = $staticIndex < 63 ? \chr((0xC0 | $staticIndex) & 0xFF) : QPack::encodeInt($staticIndex, 6, 0xC0);

                continue;
            }

            $dynamicExact = $this->table->findExact($name, $value);

            if ($dynamicExact !== null) {
                if ($this->canReference($dynamicExact, $canBlock)) {
                    $parts[] = $dynamicExact;

                    if ($dynamicExact > $referencedMaxAbs) {
                        $referencedMaxAbs = $dynamicExact;
                    }

                    $referencedAbs[$dynamicExact] = true;
                    $hasDynamicReference = true;
                } else {
                    $dynamicAbs = $this->appendLiteral($parts, $name, $value, false);

                    if ($dynamicAbs !== null) {
                        if ($dynamicAbs > $referencedMaxAbs) {
                            $referencedMaxAbs = $dynamicAbs;
                        }

                        $referencedAbs[$dynamicAbs] = true;
                        $hasDynamicReference = true;
                    }
                }

                continue;
            }

            if (!$sensitive && !$hasDynamicReference && $this->table->canInsert($name, $value)
                && !$this->wouldEvictOutstanding($name, $value)
            ) {
                $dynamicName = $this->table->findName($name);
                $staticName = QPack::staticNameIndex($name);
                $absoluteIndex = $this->insert($name, $value, $staticName, $dynamicName);

                if ($canBlock) {
                    $parts[] = $absoluteIndex;

                    if ($absoluteIndex > $referencedMaxAbs) {
                        $referencedMaxAbs = $absoluteIndex;
                    }

                    $referencedAbs[$absoluteIndex] = true;
                    $hasDynamicReference = true;

                    continue;
                }

                if ($staticName !== null) {
                    $parts[] = ($staticName < 15 ? \chr((0x50 | $staticName) & 0xFF) : QPack::encodeInt($staticName, 4, 0x50))
                        . QPack::encodeString($value, 7, 0x00, $this->huffman, 0x80);
                } elseif ($dynamicName !== null && $dynamicName < $this->knownReceivedCount) {
                    $parts[] = [
                        $dynamicName,
                        QPack::encodeString($value, 7, 0x00, $this->huffman, 0x80),
                        0x40,
                    ];

                    if ($dynamicName > $referencedMaxAbs) {
                        $referencedMaxAbs = $dynamicName;
                    }

                    $referencedAbs[$dynamicName] = true;
                    $hasDynamicReference = true;
                } else {
                    $parts[] = QPack::encodeString($name, 3, 0x20, $this->huffman, 0x08)
                        . QPack::encodeString($value, 7, 0x00, $this->huffman, 0x80);
                }

                continue;
            }

            $dynamicAbs = $this->appendLiteral($parts, $name, $value, $sensitive);

            if ($dynamicAbs !== null) {
                if ($dynamicAbs > $referencedMaxAbs) {
                    $referencedMaxAbs = $dynamicAbs;
                }

                $referencedAbs[$dynamicAbs] = true;
                $hasDynamicReference = true;
            }
        }

        $requiredInsertCount = $referencedMaxAbs < 0 ? 0 : $referencedMaxAbs + 1;
        $base = $requiredInsertCount;
        $bytes = $this->encodeRequiredInsertCount($requiredInsertCount) . "\x00";

        foreach ($parts as $part) {
            if (\is_string($part)) {
                $bytes .= $part;

                continue;
            }

            if (\is_int($part)) {
                $bytes .= QPack::encodeInt($base - $part - 1, 6, 0x80);

                continue;
            }

            $bytes .= QPack::encodeInt($base - $part[0] - 1, 4, $part[2]) . $part[1];
        }

        if ($requiredInsertCount > $this->knownReceivedCount) {
            $trackedStreamId = $streamId ?? --$this->syntheticStreamId;
            $blocked = $this->blockedStreams[$trackedStreamId] ?? 0;

            if ($requiredInsertCount > $blocked) {
                $this->blockedStreams[$trackedStreamId] = $requiredInsertCount;
            }
        }

        if ($streamId !== null && $referencedAbs !== []) {
            if (!isset($this->outstandingReferences[$streamId])) {
                if ($this->outstandingReferenceStreams >= 1024) {
                    $oldest = \array_key_first($this->outstandingReferences);
                    if ($oldest !== null) {
                        $this->releaseOutstandingReferences($oldest);
                    }
                }
                $this->outstandingReferences[$streamId] = $referencedAbs;
                $this->outstandingReferenceStreams++;
                foreach ($referencedAbs as $absoluteIndex => $_) {
                    $this->outstandingReferenceCounts[$absoluteIndex] = ($this->outstandingReferenceCounts[$absoluteIndex] ?? 0) + 1;
                }
            } else {
                foreach ($referencedAbs as $absoluteIndex => $_) {
                    if (!isset($this->outstandingReferences[$streamId][$absoluteIndex])) {
                        $this->outstandingReferences[$streamId][$absoluteIndex] = true;
                        $this->outstandingReferenceCounts[$absoluteIndex] = ($this->outstandingReferenceCounts[$absoluteIndex] ?? 0) + 1;
                    }
                }
            }
        }

        return $bytes;
    }

    public function feedDecoderStream(string $data): void
    {
        if ($data === '') {
            return;
        }
        if (\strlen($this->decoderStreamBuffer) + \strlen($data) > self::MAX_DECODER_STREAM_BUFFER) {
            $this->decoderStreamBuffer = '';

            throw new Http3Exception('QPACK decoder stream buffer exceeds maximum allowed size', 0, null, Http3ErrorCode::QPACK_DECODER_STREAM_ERROR);
        }

        $this->decoderStreamBuffer .= $data;
        $length = \strlen($this->decoderStreamBuffer);
        $offset = 0;

        while ($offset < $length) {
            $first = \ord($this->decoderStreamBuffer[$offset]);

            if (($first & 0x80) !== 0) {
                $next = 0;
                $streamId = self::tryDecodeInt($this->decoderStreamBuffer, $offset, 7, $next);

                if ($streamId === null) {
                    break;
                }

                $offset = $next;

                if (isset($this->blockedStreams[$streamId])) {
                    $this->knownReceivedCount = \max($this->knownReceivedCount, $this->blockedStreams[$streamId]);
                    unset($this->blockedStreams[$streamId]);
                }

                if (isset($this->outstandingReferences[$streamId])) {
                    $this->releaseOutstandingReferences($streamId);
                }

                continue;
            }

            if (($first & 0xC0) === 0x40) {
                $next = 0;
                $streamId = self::tryDecodeInt($this->decoderStreamBuffer, $offset, 6, $next);

                if ($streamId === null) {
                    break;
                }

                $offset = $next;

                unset($this->blockedStreams[$streamId]);
                if (isset($this->outstandingReferences[$streamId])) {
                    $this->releaseOutstandingReferences($streamId);
                }

                continue;
            }

            $next = 0;
            $increment = self::tryDecodeInt($this->decoderStreamBuffer, $offset, 6, $next);

            if ($increment === null) {
                break;
            }

            $offset = $next;
            $this->knownReceivedCount = \min(
                $this->table->insertCount(),
                $this->knownReceivedCount + $increment,
            );
        }

        if ($offset > 0) {
            $this->decoderStreamBuffer = $offset >= $length ? '' : \substr($this->decoderStreamBuffer, $offset);
        }
    }

    private static function isSensitive(string $name): bool
    {
        if (isset(self::SENSITIVE_HEADERS[$name])) {
            return true;
        }

        $length = \strlen($name);

        if ($length !== 6 && $length !== 10 && $length !== 13 && $length !== 19) {
            return false;
        }

        return isset(self::SENSITIVE_HEADERS[\strtolower($name)]);
    }

    private function canReference(int $absoluteIndex, bool $canBlock): bool
    {
        return $absoluteIndex < $this->knownReceivedCount || $canBlock;
    }

    private function wouldEvictOutstanding(string $name, string $value): bool
    {
        if ($this->outstandingReferenceCounts === []) {
            return false;
        }

        $candidates = $this->table->evictionCandidates($this->table->entrySize($name, $value));

        foreach ($candidates as $absoluteIndex) {
            if (isset($this->outstandingReferenceCounts[$absoluteIndex])) {
                return true;
            }
        }

        return false;
    }

    private function releaseOutstandingReferences(int $streamId): void
    {
        if (!isset($this->outstandingReferences[$streamId])) {
            return;
        }

        foreach ($this->outstandingReferences[$streamId] as $absoluteIndex => $_) {
            $count = ($this->outstandingReferenceCounts[$absoluteIndex] ?? 0) - 1;
            if ($count <= 0) {
                unset($this->outstandingReferenceCounts[$absoluteIndex]);
            } else {
                $this->outstandingReferenceCounts[$absoluteIndex] = $count;
            }
        }

        unset($this->outstandingReferences[$streamId]);
        $this->outstandingReferenceStreams--;
    }

    private function insert(string $name, string $value, ?int $staticNameIndex, ?int $dynamicNameIndex): int
    {
        if ($staticNameIndex !== null) {
            $this->encoderInstructions .= QPack::encodeInt($staticNameIndex, 6, 0xC0);
            $this->encoderInstructions .= QPack::encodeString($value, 7, 0x00, $this->huffman, 0x80);
        } elseif ($dynamicNameIndex !== null) {
            $this->encoderInstructions .= QPack::encodeInt($dynamicNameIndex, 6, 0x80);
            $this->encoderInstructions .= QPack::encodeString($value, 7, 0x00, $this->huffman, 0x80);
        } else {
            $this->encoderInstructions .= QPack::encodeString($name, 5, 0x40, $this->huffman, 0x20);
            $this->encoderInstructions .= QPack::encodeString($value, 7, 0x00, $this->huffman, 0x80);
        }

        return $this->table->insert($name, $value);
    }

    /**
     * Appends a literal field line representation and returns the referenced
     * dynamic name absolute index, if any.
     *
     * @param list<string|int|array{0: int, 1: string, 2: int}> $parts
     */
    private function appendLiteral(array &$parts, string $name, string $value, bool $sensitive): ?int
    {
        $staticName = QPack::staticNameIndex($name);

        if ($staticName !== null) {
            $firstByte = 0x50 | ($sensitive ? 0x20 : 0);
            $prefix = $staticName < 15
                ? \chr(($firstByte | $staticName) & 0xFF)
                : QPack::encodeInt($staticName, 4, $firstByte);
            $parts[] = $prefix . QPack::encodeString($value, 7, 0x00, $this->huffman, 0x80);

            return null;
        }

        $dynamicName = $this->table->findName($name);

        if ($dynamicName !== null && $dynamicName < $this->knownReceivedCount) {
            $parts[] = [
                $dynamicName,
                QPack::encodeString($value, 7, 0x00, $this->huffman, 0x80),
                0x40 | ($sensitive ? 0x20 : 0),
            ];

            return $dynamicName;
        }

        $parts[] = QPack::encodeString($name, 3, 0x20 | ($sensitive ? 0x10 : 0), $this->huffman, 0x08)
            . QPack::encodeString($value, 7, 0x00, $this->huffman, 0x80);

        return null;
    }

    private function encodeRequiredInsertCount(int $requiredInsertCount): string
    {
        if ($requiredInsertCount === 0) {
            return "\x00";
        }

        $maxEntries = \intdiv($this->maxTableCapacity, QPackDynamicTable::ENTRY_OVERHEAD);

        if ($maxEntries <= 0) {
            throw new Http3Exception('QPACK dynamic table capacity is too small for dynamic references');
        }

        $fullRange = 2 * $maxEntries;
        $encoded = ($requiredInsertCount % $fullRange) + 1;

        return QPack::encodeInt($encoded, 8, 0x00);
    }

    private static function tryDecodeInt(string $data, int $offset, int $prefixBits, int &$next): ?int
    {
        $length = \strlen($data);

        if ($offset >= $length) {
            $next = $offset;

            return null;
        }

        $first = \ord($data[$offset]);
        $max = (1 << $prefixBits) - 1;
        $value = $first & $max;
        $position = $offset + 1;

        if ($value < $max) {
            $next = $position;

            return $value;
        }

        $shift = 0;

        while (true) {
            if ($position >= $length) {
                $next = $offset;

                return null;
            }

            $byte = \ord($data[$position++]);
            $bits = $byte & 0x7F;

            if ($shift > 56 || ($shift === 56 && $bits > 0x3F)) {
                throw new Http3Exception('QPACK integer is too large', 0, null, Http3ErrorCode::QPACK_DECODER_STREAM_ERROR);
            }

            $value += $bits << $shift;

            if ($value > \Renesans\Quic\VarInt::MAX) {
                throw new Http3Exception('QPACK integer is too large', 0, null, Http3ErrorCode::QPACK_DECODER_STREAM_ERROR);
            }

            if (($byte & 0x80) === 0) {
                $next = $position;

                return $value;
            }

            $shift += 7;
        }
    }
}
