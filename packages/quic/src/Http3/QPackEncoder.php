<?php

declare(strict_types=1);

namespace Renesans\Quic\Http3;

/**
 * Stateful QPACK encoder with dynamic table, encoder stream instructions and
 * decoder stream acknowledgements (RFC 9204).
 */
final class QPackEncoder
{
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

    /** @var array<int, list<int>> Stream ID => referenced absolute indices awaiting section acknowledgment. */
    private array $outstandingReferences = [];

    private int $syntheticStreamId = 0;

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
        $canBlock = \count($this->blockedStreams) < $this->maxBlockedStreams;
        $hasDynamicReference = false;
        $referencedMaxAbs = -1;
        /** @var list<int> $referencedAbs */
        $referencedAbs = [];

        /**
         * @var list<array{kind: string, index: int, abs: int, name: string, value: string, sensitive: bool}> $tokens
         */
        $tokens = [];

        foreach ($headers as [$name, $value]) {
            $sensitive = isset(self::SENSITIVE_HEADERS[\strtolower($name)]);

            $staticIndex = QPack::staticIndex($name, $value);

            if ($staticIndex !== null) {
                $tokens[] = [
                    'kind' => 'static_index',
                    'index' => $staticIndex,
                    'abs' => 0,
                    'name' => $name,
                    'value' => $value,
                    'sensitive' => false,
                ];

                continue;
            }

            $dynamicExact = $this->table->findExact($name, $value);

            if ($dynamicExact !== null) {
                if ($this->canReference($dynamicExact, $canBlock)) {
                    $tokens[] = [
                        'kind' => 'dynamic_index',
                        'index' => 0,
                        'abs' => $dynamicExact,
                        'name' => $name,
                        'value' => $value,
                        'sensitive' => false,
                    ];
                    $referencedMaxAbs = \max($referencedMaxAbs, $dynamicExact);
                    $referencedAbs[] = $dynamicExact;
                    $hasDynamicReference = true;
                } else {
                    $tokens[] = $this->literalToken($name, $value, false);

                    if ($tokens[\count($tokens) - 1]['kind'] === 'literal_dynamic_name') {
                        $referencedMaxAbs = \max($referencedMaxAbs, $tokens[\count($tokens) - 1]['abs']);
                        $referencedAbs[] = $tokens[\count($tokens) - 1]['abs'];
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
                    $tokens[] = [
                        'kind' => 'dynamic_index',
                        'index' => 0,
                        'abs' => $absoluteIndex,
                        'name' => $name,
                        'value' => $value,
                        'sensitive' => false,
                    ];
                    $referencedMaxAbs = \max($referencedMaxAbs, $absoluteIndex);
                    $referencedAbs[] = $absoluteIndex;
                    $hasDynamicReference = true;

                    continue;
                }

                if ($staticName !== null) {
                    $tokens[] = [
                        'kind' => 'literal_static_name',
                        'index' => $staticName,
                        'abs' => 0,
                        'name' => $name,
                        'value' => $value,
                        'sensitive' => false,
                    ];
                } elseif ($dynamicName !== null && $dynamicName < $this->knownReceivedCount) {
                    $tokens[] = [
                        'kind' => 'literal_dynamic_name',
                        'index' => 0,
                        'abs' => $dynamicName,
                        'name' => $name,
                        'value' => $value,
                        'sensitive' => false,
                    ];
                    $referencedMaxAbs = \max($referencedMaxAbs, $dynamicName);
                    $referencedAbs[] = $dynamicName;
                    $hasDynamicReference = true;
                } else {
                    $tokens[] = [
                        'kind' => 'literal',
                        'index' => 0,
                        'abs' => 0,
                        'name' => $name,
                        'value' => $value,
                        'sensitive' => false,
                    ];
                }

                continue;
            }

            $token = $this->literalToken($name, $value, $sensitive);
            $tokens[] = $token;

            if ($token['kind'] === 'literal_dynamic_name') {
                $referencedMaxAbs = \max($referencedMaxAbs, $token['abs']);
                $referencedAbs[] = $token['abs'];
                $hasDynamicReference = true;
            }
        }

        $requiredInsertCount = $referencedMaxAbs < 0 ? 0 : $referencedMaxAbs + 1;
        $base = $requiredInsertCount;
        $bytes = $this->encodeRequiredInsertCount($requiredInsertCount) . "\x00";

        foreach ($tokens as $token) {
            switch ($token['kind']) {
                case 'static_index':
                    $bytes .= QPack::encodeInt($token['index'], 6, 0xC0);
                    break;
                case 'dynamic_index':
                    $relative = $base - $token['abs'] - 1;
                    $bytes .= QPack::encodeInt($relative, 6, 0x80);
                    break;
                case 'literal_static_name':
                    $bytes .= QPack::encodeInt($token['index'], 4, 0x50 | ($token['sensitive'] ? 0x20 : 0));
                    $bytes .= QPack::encodeString($token['value'], 7, 0x00, $this->huffman, 0x80);
                    break;
                case 'literal_dynamic_name':
                    $relative = $base - $token['abs'] - 1;
                    $bytes .= QPack::encodeInt($relative, 4, 0x40 | ($token['sensitive'] ? 0x20 : 0));
                    $bytes .= QPack::encodeString($token['value'], 7, 0x00, $this->huffman, 0x80);
                    break;
                default:
                    $bytes .= QPack::encodeString(
                        $token['name'],
                        3,
                        0x20 | ($token['sensitive'] ? 0x10 : 0),
                        $this->huffman,
                        0x08,
                    );
                    $bytes .= QPack::encodeString($token['value'], 7, 0x00, $this->huffman, 0x80);
                    break;
            }
        }

        if ($requiredInsertCount > $this->knownReceivedCount) {
            $trackedStreamId = $streamId ?? --$this->syntheticStreamId;
            $this->blockedStreams[$trackedStreamId] = \max(
                $this->blockedStreams[$trackedStreamId] ?? 0,
                $requiredInsertCount,
            );
        }

        if ($streamId !== null && $referencedAbs !== []) {
            $existing = $this->outstandingReferences[$streamId] ?? [];
            $this->outstandingReferences[$streamId] = \array_values(\array_unique([...$existing, ...$referencedAbs]));
        }

        return $bytes;
    }

    public function feedDecoderStream(string $data): void
    {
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

                unset($this->outstandingReferences[$streamId]);

                continue;
            }

            if (($first & 0xC0) === 0x40) {
                $next = 0;
                $streamId = self::tryDecodeInt($this->decoderStreamBuffer, $offset, 6, $next);

                if ($streamId === null) {
                    break;
                }

                $offset = $next;
                unset($this->blockedStreams[$streamId], $this->outstandingReferences[$streamId]);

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
            $this->decoderStreamBuffer = \substr($this->decoderStreamBuffer, $offset);
        }
    }

    private function canReference(int $absoluteIndex, bool $canBlock): bool
    {
        return $absoluteIndex < $this->knownReceivedCount || $canBlock;
    }

    private function wouldEvictOutstanding(string $name, string $value): bool
    {
        $candidates = $this->table->evictionCandidates($this->table->entrySize($name, $value));

        if ($candidates === []) {
            return false;
        }

        foreach ($this->outstandingReferences as $referenced) {
            if (\array_intersect($candidates, $referenced) !== []) {
                return true;
            }
        }

        return false;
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
     * @return array{kind: string, index: int, abs: int, name: string, value: string, sensitive: bool}
     */
    private function literalToken(string $name, string $value, bool $sensitive): array
    {
        $staticName = QPack::staticNameIndex($name);

        if ($staticName !== null) {
            return [
                'kind' => 'literal_static_name',
                'index' => $staticName,
                'abs' => 0,
                'name' => $name,
                'value' => $value,
                'sensitive' => $sensitive,
            ];
        }

        $dynamicName = $this->table->findName($name);

        if ($dynamicName !== null && $this->canReference($dynamicName, false)) {
            return [
                'kind' => 'literal_dynamic_name',
                'index' => 0,
                'abs' => $dynamicName,
                'name' => $name,
                'value' => $value,
                'sensitive' => $sensitive,
            ];
        }

        return [
            'kind' => 'literal',
            'index' => 0,
            'abs' => 0,
            'name' => $name,
            'value' => $value,
            'sensitive' => $sensitive,
        ];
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
            $value += ($byte & 0x7F) << $shift;

            if (($byte & 0x80) === 0) {
                $next = $position;

                return $value;
            }

            $shift += 7;

            if ($shift > 56) {
                throw new Http3Exception('QPACK integer is too large');
            }
        }
    }
}
