<?php

declare(strict_types=1);

namespace Renesans\Quic\Http3;

use Renesans\Http2\Hpack\HpackHuffman;

/**
 * Stateful QPACK decoder with dynamic table, encoder stream instruction
 * processing, blocked field sections and decoder stream feedback (RFC 9204).
 */
final class QPackDecoder
{
    public const int MAX_ENCODER_STREAM_BUFFER = 65_536;
    public const int MAX_BLOCKED_BYTES = 1_048_576;

    private QPackDynamicTable $table;

    private int $maxTableCapacity;

    private string $encoderStreamBuffer = '';

    private string $decoderInstructions = '';

    private int $insertCountReported = 0;

    /** @var array<int, array{block: string, required: int}> */
    private array $blocked = [];

    private int $blockedBytes = 0;

    private int $maxBlockedStreams;

    public function __construct(
        int $maxTableCapacity = 0,
        int $maxBlockedStreams = 0,
        private readonly int $maxBlockedBytes = self::MAX_BLOCKED_BYTES,
        private readonly int $maxEncoderStreamBuffer = self::MAX_ENCODER_STREAM_BUFFER,
    ) {
        if ($maxTableCapacity < 0) {
            throw new Http3Exception('QPACK max table capacity must not be negative');
        }

        if ($maxBlockedStreams < 0) {
            throw new Http3Exception('QPACK max blocked streams must not be negative');
        }

        if ($maxBlockedBytes < 0 || $maxEncoderStreamBuffer < 0) {
            throw new Http3Exception('QPACK buffer limits must not be negative');
        }

        $this->maxBlockedStreams = $maxBlockedStreams;
        $this->maxTableCapacity = $maxTableCapacity;
        $this->table = new QPackDynamicTable(0);
    }

    public function maxBlockedStreams(): int
    {
        return $this->maxBlockedStreams;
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

    public function insertCount(): int
    {
        return $this->table->insertCount();
    }

    public function setMaxTableCapacity(int $maxTableCapacity): void
    {
        if ($maxTableCapacity < 0) {
            throw new Http3Exception('QPACK max table capacity must not be negative');
        }

        $this->maxTableCapacity = $maxTableCapacity;

        if ($this->table->capacity() > $maxTableCapacity) {
            $this->table->setCapacity($maxTableCapacity);
        }
    }

    public function cancelStream(int $streamId): void
    {
        if ($streamId < 0) {
            throw new Http3Exception('QPACK stream ID must not be negative');
        }

        if (isset($this->blocked[$streamId])) {
            $this->blockedBytes -= \strlen($this->blocked[$streamId]['block']);
            unset($this->blocked[$streamId]);
        }
        $this->decoderInstructions .= QPack::encodeInt($streamId, 6, 0x40);
    }

    public function hasPendingDecoderInstructions(): bool
    {
        return $this->decoderInstructions !== '';
    }

    public function takeDecoderInstructions(): string
    {
        $instructions = $this->decoderInstructions;
        $this->decoderInstructions = '';

        return $instructions;
    }

    /**
     * @return array<int, int> Blocked stream ID => required insert count.
     */
    public function blockedStreams(): array
    {
        $result = [];

        foreach ($this->blocked as $streamId => $entry) {
            $result[$streamId] = $entry['required'];
        }

        return $result;
    }

    public function isBlocked(int $streamId): bool
    {
        return isset($this->blocked[$streamId]);
    }

    public function feedEncoderStream(string $data): void
    {
        if ($data === '') {
            return;
        }
        if (\strlen($this->encoderStreamBuffer) + \strlen($data) > $this->maxEncoderStreamBuffer) {
            $this->encoderStreamBuffer = '';

            throw new Http3Exception('QPACK encoder stream buffer exceeds maximum allowed size', 0, null, Http3ErrorCode::QPACK_ENCODER_STREAM_ERROR);
        }

        $this->encoderStreamBuffer .= $data;
        $length = \strlen($this->encoderStreamBuffer);
        $offset = 0;

        try {
            while ($offset < $length) {
                $first = \ord($this->encoderStreamBuffer[$offset]);

                if (($first & 0xE0) === 0x20) {
                    $next = 0;
                    $capacity = self::tryDecodeInt($this->encoderStreamBuffer, $offset, 5, $next);

                    if ($capacity === null) {
                        break;
                    }

                    if ($capacity > $this->maxTableCapacity) {
                        throw new Http3Exception('QPACK encoder set dynamic table capacity above negotiated maximum', 0, null, Http3ErrorCode::QPACK_ENCODER_STREAM_ERROR);
                    }

                    $this->table->setCapacity($capacity);
                    $offset = $next;

                    continue;
                }

                if (($first & 0x80) !== 0) {
                    $next = 0;
                    $index = self::tryDecodeInt($this->encoderStreamBuffer, $offset, 6, $next);

                    if ($index === null) {
                        break;
                    }

                    $valueNext = 0;
                    $value = self::tryDecodeString($this->encoderStreamBuffer, $next, 7, 0x80, $valueNext);

                    if ($value === null) {
                        break;
                    }

                    $isStatic = ($first & 0x40) !== 0;
                    $name = $isStatic ? QPack::staticEntry($index)[0] : $this->table->get($index)[0];
                    $this->table->insert($name, $value);
                    $offset = $valueNext;

                    continue;
                }

                if (($first & 0xC0) === 0x40) {
                    $next = 0;
                    $name = self::tryDecodeString($this->encoderStreamBuffer, $offset, 5, 0x20, $next);

                    if ($name === null) {
                        break;
                    }

                    $valueNext = 0;
                    $value = self::tryDecodeString($this->encoderStreamBuffer, $next, 7, 0x80, $valueNext);

                    if ($value === null) {
                        break;
                    }

                    $this->table->insert($name, $value);
                    $offset = $valueNext;

                    continue;
                }

                if (($first & 0xE0) === 0x00) {
                    $next = 0;
                    $index = self::tryDecodeInt($this->encoderStreamBuffer, $offset, 5, $next);

                    if ($index === null) {
                        break;
                    }

                    [$name, $value] = $this->table->get($index);
                    $this->table->insert($name, $value);
                    $offset = $next;

                    continue;
                }

                throw new Http3Exception('Unknown QPACK encoder stream instruction', 0, null, Http3ErrorCode::QPACK_ENCODER_STREAM_ERROR);
            }
        } catch (Http3Exception $exception) {
            if ($exception->errorCode() === null) {
                throw new Http3Exception($exception->getMessage(), 0, $exception, Http3ErrorCode::QPACK_ENCODER_STREAM_ERROR, null);
            }

            throw $exception;
        }

        if ($offset > 0) {
            $this->encoderStreamBuffer = $offset >= $length ? '' : \substr($this->encoderStreamBuffer, $offset);
        }

        $newInserts = $this->table->insertCount() - $this->insertCountReported;

        if ($newInserts > 0) {
            $this->decoderInstructions .= QPack::encodeInt($newInserts, 6, 0x00);
            $this->insertCountReported = $this->table->insertCount();
        }
    }

    /**
     * @return list<array{0: string, 1: string}>
     */
    public function tryDecode(string $block, int $streamId = 0): ?array
    {
        try {
            return $this->decode($block, $streamId);
        } catch (QPackBlockedException) {
            return null;
        }
    }

    /**
     * @return list<array{0: string, 1: string}>
     */
    public function resumeStream(int $streamId): ?array
    {
        $blocked = $this->blocked[$streamId] ?? null;

        if ($blocked === null) {
            return null;
        }

        return $this->tryDecode($blocked['block'], $streamId);
    }

    /**
     * @return list<array{streamId: int, headers: list<array{0: string, 1: string}>}>
     */
    public function resumeBlocked(): array
    {
        $decoded = [];

        foreach (\array_keys($this->blocked) as $streamId) {
            $headers = $this->resumeStream($streamId);

            if ($headers !== null) {
                $decoded[] = ['streamId' => $streamId, 'headers' => $headers];
            }
        }

        return $decoded;
    }

    /**
     * @return list<array{0: string, 1: string}>
     */
    public function decode(string $block, int $streamId = 0): array
    {
        try {
            return $this->decodeInternal($block, $streamId);
        } catch (QPackBlockedException $exception) {
            throw $exception;
        } catch (Http3Exception $exception) {
            if ($exception->errorCode() === null) {
                throw new Http3Exception($exception->getMessage(), 0, $exception, Http3ErrorCode::QPACK_DECOMPRESSION_FAILED, $streamId);
            }

            throw $exception;
        }
    }

    /**
     * @return list<array{0: string, 1: string}>
     */
    private function decodeInternal(string $block, int $streamId): array
    {
        $offset = 0;
        $length = \strlen($block);

        if ($length < 1) {
            throw new Http3Exception('Empty QPACK field section');
        }

        $prefix = $this->decodePrefix($block, $offset, $length, $streamId);
        $requiredInsertCount = $prefix['requiredInsertCount'];
        $base = $prefix['base'];
        $table = $this->table;
        $staticTable = QPack::staticTable();
        $staticCount = \count($staticTable);
        $headers = [];
        $maxReferencedAbs = -1;

        while ($offset < $length) {
            $first = \ord($block[$offset]);

            if (($first & 0x80) !== 0) {
                $headers[] = self::decodeIndexedField(
                    $block,
                    $offset,
                    $length,
                    $first,
                    $base,
                    $staticTable,
                    $staticCount,
                    $table,
                    $maxReferencedAbs,
                );
                continue;
            }

            if (($first & 0xF0) === 0x10) {
                $headers[] = self::decodePostBaseIndexedField(
                    $block,
                    $offset,
                    $length,
                    $first,
                    $base,
                    $table,
                    $maxReferencedAbs,
                );
                continue;
            }

            if (($first & 0xC0) === 0x40) {
                $headers[] = self::decodeLiteralWithNameReference(
                    $block,
                    $offset,
                    $length,
                    $first,
                    $base,
                    $staticTable,
                    $staticCount,
                    $table,
                    $maxReferencedAbs,
                );
                continue;
            }

            if (($first & 0xE0) === 0x20) {
                $headers[] = self::decodeLiteralWithLiteralName($block, $offset, $length, $first);
                continue;
            }

            if (($first & 0xF0) === 0x00) {
                $headers[] = self::decodeLiteralWithPostBaseNameReference(
                    $block,
                    $offset,
                    $length,
                    $first,
                    $base,
                    $table,
                    $maxReferencedAbs,
                );
                continue;
            }

            throw new Http3Exception('Unsupported QPACK field line representation');
        }

        if ($maxReferencedAbs >= $requiredInsertCount && $maxReferencedAbs >= 0) {
            throw new Http3Exception('QPACK Required Insert Count does not cover all dynamic references');
        }

        if (isset($this->blocked[$streamId])) {
            $this->blockedBytes -= \strlen($this->blocked[$streamId]['block']);
            unset($this->blocked[$streamId]);
        }

        if ($requiredInsertCount > 0 && $streamId >= 0) {
            $this->decoderInstructions .= QPack::encodeInt($streamId, 7, 0x80);
        }

        return $headers;
    }

    /**
     * @return array{requiredInsertCount: int, base: int}
     */
    private function decodePrefix(string $block, int &$offset, int $length, int $streamId): array
    {
        $first = \ord($block[$offset++]);

        if ($first < 255) {
            $encodedInsertCount = $first;
        } else {
            $encodedInsertCount = QPack::decodeIntFromByte($block, $offset, 8, $first);
        }

        $requiredInsertCount = $encodedInsertCount === 0
            ? 0
            : $this->reconstructRequiredInsertCount($encodedInsertCount);

        if ($offset >= $length) {
            throw new Http3Exception('Truncated QPACK prefix');
        }

        $firstBase = \ord($block[$offset++]);
        $negativeBase = ($firstBase & 0x80) !== 0;
        $deltaBase = $firstBase & 0x7F;

        if ($deltaBase === 0x7F) {
            $deltaBase = QPack::decodeIntFromByte($block, $offset, 7, $firstBase);
        }

        $base = $negativeBase
            ? $requiredInsertCount - $deltaBase - 1
            : $requiredInsertCount + $deltaBase;

        if ($base < 0) {
            throw new Http3Exception('Invalid QPACK delta base');
        }

        if ($requiredInsertCount > $this->table->insertCount()) {
            if (!isset($this->blocked[$streamId])) {
                if (\count($this->blocked) >= $this->maxBlockedStreams) {
                    throw new Http3Exception('QPACK blocked streams limit exceeded', 0, null, Http3ErrorCode::QPACK_DECOMPRESSION_FAILED, $streamId);
                }

                if ($this->blockedBytes + \strlen($block) > $this->maxBlockedBytes) {
                    throw new Http3Exception('QPACK blocked section buffer limit exceeded', 0, null, Http3ErrorCode::QPACK_DECOMPRESSION_FAILED, $streamId);
                }
            } else {
                $this->blockedBytes -= \strlen($this->blocked[$streamId]['block']);
            }

            $this->blocked[$streamId] = ['block' => $block, 'required' => $requiredInsertCount];
            $this->blockedBytes += \strlen($block);

            throw new QPackBlockedException($streamId, $requiredInsertCount);
        }

        return ['requiredInsertCount' => $requiredInsertCount, 'base' => $base];
    }

    /**
     * @param array<int, array{0: string, 1: string}> $staticTable
     * @return array{0: string, 1: string}
     */
    private static function decodeIndexedField(
        string $block,
        int &$offset,
        int $length,
        int $first,
        int $base,
        array $staticTable,
        int $staticCount,
        QPackDynamicTable $table,
        int &$maxReferencedAbs,
    ): array {
        $offset++;
        $isStatic = ($first & 0x40) !== 0;
        $index = $first & 0x3F;

        if ($index === 0x3F) {
            $index = QPack::decodeIntFromByte($block, $offset, 6, $first);
        }

        if ($isStatic) {
            if ($index >= $staticCount) {
                throw new Http3Exception('Unknown QPACK static table index: ' . $index);
            }

            return $staticTable[$index];
        }

        $absoluteIndex = $base - $index - 1;
        $entry = $table->get($absoluteIndex);

        if ($absoluteIndex > $maxReferencedAbs) {
            $maxReferencedAbs = $absoluteIndex;
        }

        return $entry;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private static function decodePostBaseIndexedField(
        string $block,
        int &$offset,
        int $length,
        int $first,
        int $base,
        QPackDynamicTable $table,
        int &$maxReferencedAbs,
    ): array {
        $offset++;
        $index = $first & 0x0F;

        if ($index === 0x0F) {
            $index = QPack::decodeIntFromByte($block, $offset, 4, $first);
        }

        $absoluteIndex = $base + $index;
        $entry = $table->get($absoluteIndex);

        if ($absoluteIndex > $maxReferencedAbs) {
            $maxReferencedAbs = $absoluteIndex;
        }

        return $entry;
    }

    /**
     * @param array<int, array{0: string, 1: string}> $staticTable
     * @return array{0: string, 1: string}
     */
    private static function decodeLiteralWithNameReference(
        string $block,
        int &$offset,
        int $length,
        int $first,
        int $base,
        array $staticTable,
        int $staticCount,
        QPackDynamicTable $table,
        int &$maxReferencedAbs,
    ): array {
        $offset++;
        $isStatic = ($first & 0x10) !== 0;
        $index = $first & 0x0F;

        if ($index === 0x0F) {
            $index = QPack::decodeIntFromByte($block, $offset, 4, $first);
        }

        $value = QPack::decodeString($block, $offset, 7, 0x80);

        if ($isStatic) {
            if ($index >= $staticCount) {
                throw new Http3Exception('Unknown QPACK static table index: ' . $index);
            }

            $name = $staticTable[$index][0];
        } else {
            $absoluteIndex = $base - $index - 1;
            $name = $table->get($absoluteIndex)[0];

            if ($absoluteIndex > $maxReferencedAbs) {
                $maxReferencedAbs = $absoluteIndex;
            }
        }

        return [$name, $value];
    }

    /**
     * @return array{0: string, 1: string}
     */
    private static function decodeLiteralWithLiteralName(
        string $block,
        int &$offset,
        int $length,
        int $first,
    ): array {
        $offset++;
        $huffmanName = ($first & 0x08) !== 0;
        $nameLength = $first & 0x07;

        if ($nameLength === 0x07) {
            $shift = 0;

            while (true) {
                if ($offset >= $length) {
                    throw new Http3Exception('Truncated QPACK integer');
                }

                $byte = \ord($block[$offset++]);
                $nameLength += ($byte & 0x7F) << $shift;

                if (($byte & 0x80) === 0) {
                    break;
                }

                $shift += 7;

                if ($shift > 56) {
                    throw new Http3Exception('QPACK integer is too large');
                }
            }
        }

        if ($offset + $nameLength > $length) {
            throw new Http3Exception('Truncated QPACK field name');
        }

        if ($nameLength === 0) {
            $name = '';
        } else {
            $rawOffset = $offset;
            $offset += $nameLength;
            if (!$huffmanName) {
                $name = \substr($block, $rawOffset, $nameLength);
            } elseif ($nameLength <= HpackHuffman::DECODE_CACHE_MAX_INPUT) {
                $name = QPackHuffman::decode(\substr($block, $rawOffset, $nameLength));
            } else {
                $name = QPackHuffman::decodeSlice($block, $rawOffset, $nameLength);
            }
        }

        $value = QPack::decodeString($block, $offset, 7, 0x80);

        return [$name, $value];
    }

    /**
     * @return array{0: string, 1: string}
     */
    private static function decodeLiteralWithPostBaseNameReference(
        string $block,
        int &$offset,
        int $length,
        int $first,
        int $base,
        QPackDynamicTable $table,
        int &$maxReferencedAbs,
    ): array {
        $offset++;
        $index = $first & 0x07;

        if ($index === 0x07) {
            $index = QPack::decodeIntFromByte($block, $offset, 3, $first);
        }

        $absoluteIndex = $base + $index;
        $name = $table->get($absoluteIndex)[0];

        if ($absoluteIndex > $maxReferencedAbs) {
            $maxReferencedAbs = $absoluteIndex;
        }

        $value = QPack::decodeString($block, $offset, 7, 0x80);

        return [$name, $value];
    }

    private function reconstructRequiredInsertCount(int $encodedInsertCount): int
    {
        if ($encodedInsertCount === 0) {
            return 0;
        }

        $maxEntries = \intdiv($this->maxTableCapacity, QPackDynamicTable::ENTRY_OVERHEAD);

        if ($maxEntries <= 0) {
            throw new Http3Exception('Dynamic QPACK table is not enabled');
        }

        $fullRange = 2 * $maxEntries;

        if ($encodedInsertCount > $fullRange) {
            throw new Http3Exception('Invalid QPACK Required Insert Count');
        }

        $totalInserts = $this->table->insertCount();
        $maxValue = $totalInserts + $maxEntries;
        $maxWrapped = \intdiv($maxValue, $fullRange) * $fullRange;
        $requiredInsertCount = $maxWrapped + $encodedInsertCount - 1;

        if ($requiredInsertCount > $maxValue) {
            if ($requiredInsertCount <= $fullRange) {
                throw new Http3Exception('Invalid QPACK Required Insert Count');
            }

            $requiredInsertCount -= $fullRange;
        }

        if ($requiredInsertCount === 0) {
            throw new Http3Exception('Invalid QPACK Required Insert Count');
        }

        return $requiredInsertCount;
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
                throw new Http3Exception('QPACK integer is too large', 0, null, Http3ErrorCode::QPACK_ENCODER_STREAM_ERROR);
            }

            $value += $bits << $shift;

            if ($value > \Renesans\Quic\VarInt::MAX) {
                throw new Http3Exception('QPACK integer is too large', 0, null, Http3ErrorCode::QPACK_ENCODER_STREAM_ERROR);
            }

            if (($byte & 0x80) === 0) {
                $next = $position;

                return $value;
            }

            $shift += 7;
        }
    }

    private static function tryDecodeString(string $data, int $offset, int $prefixBits, int $huffmanBit, int &$next): ?string
    {
        if ($offset >= \strlen($data)) {
            $next = $offset;

            return null;
        }

        $first = \ord($data[$offset]);
        $huffman = ($first & $huffmanBit) !== 0;
        $position = 0;
        $length = self::tryDecodeInt($data, $offset, $prefixBits, $position);

        if ($length === null) {
            $next = $offset;

            return null;
        }

        if ($length > \strlen($data) - $position) {
            $next = $offset;

            return null;
        }

        $string = \substr($data, $position, $length);
        $next = $position + $length;

        return $huffman ? QPackHuffman::decode($string) : $string;
    }
}
