<?php

declare(strict_types=1);

namespace Renesans\Http2\Hpack;

use Renesans\Http2\Exception\CompressionException;

final class HpackHuffman
{
    public const int EOS = 256;

    /**
     * @var list<array{0: int, 1: int}>
     */
    private const array TABLE = [
        [8184, 13], [8388568, 23], [268435426, 28], [268435427, 28], [268435428, 28], [268435429, 28], [268435430, 28], [268435431, 28],
        [268435432, 28], [16777194, 24], [1073741820, 30], [268435433, 28], [268435434, 28], [1073741821, 30], [268435435, 28], [268435436, 28],
        [268435437, 28], [268435438, 28], [268435439, 28], [268435440, 28], [268435441, 28], [268435442, 28], [1073741822, 30], [268435443, 28],
        [268435444, 28], [268435445, 28], [268435446, 28], [268435447, 28], [268435448, 28], [268435449, 28], [268435450, 28], [268435451, 28],
        [20, 6], [1016, 10], [1017, 10], [4090, 12], [8185, 13], [21, 6], [248, 8], [2042, 11],
        [1018, 10], [1019, 10], [249, 8], [2043, 11], [250, 8], [22, 6], [23, 6], [24, 6],
        [0, 5], [1, 5], [2, 5], [25, 6], [26, 6], [27, 6], [28, 6], [29, 6],
        [30, 6], [31, 6], [92, 7], [251, 8], [32764, 15], [32, 6], [4091, 12], [1020, 10],
        [8186, 13], [33, 6], [93, 7], [94, 7], [95, 7], [96, 7], [97, 7], [98, 7],
        [99, 7], [100, 7], [101, 7], [102, 7], [103, 7], [104, 7], [105, 7], [106, 7],
        [107, 7], [108, 7], [109, 7], [110, 7], [111, 7], [112, 7], [113, 7], [114, 7],
        [252, 8], [115, 7], [253, 8], [8187, 13], [524272, 19], [8188, 13], [16380, 14], [34, 6],
        [32765, 15], [3, 5], [35, 6], [4, 5], [36, 6], [5, 5], [37, 6], [38, 6],
        [39, 6], [6, 5], [116, 7], [117, 7], [40, 6], [41, 6], [42, 6], [7, 5],
        [43, 6], [118, 7], [44, 6], [8, 5], [9, 5], [45, 6], [119, 7], [120, 7],
        [121, 7], [122, 7], [123, 7], [32766, 15], [2044, 11], [16381, 14], [8189, 13], [268435452, 28],
        [1048550, 20], [4194258, 22], [1048551, 20], [1048552, 20], [4194259, 22], [4194260, 22], [4194261, 22], [8388569, 23],
        [4194262, 22], [8388570, 23], [8388571, 23], [8388572, 23], [8388573, 23], [8388574, 23], [16777195, 24], [8388575, 23],
        [16777196, 24], [16777197, 24], [4194263, 22], [8388576, 23], [16777198, 24], [8388577, 23], [8388578, 23], [8388579, 23],
        [8388580, 23], [2097116, 21], [4194264, 22], [8388581, 23], [4194265, 22], [8388582, 23], [8388583, 23], [16777199, 24],
        [4194266, 22], [2097117, 21], [1048553, 20], [4194267, 22], [4194268, 22], [8388584, 23], [8388585, 23], [2097118, 21],
        [8388586, 23], [4194269, 22], [4194270, 22], [16777200, 24], [2097119, 21], [4194271, 22], [8388587, 23], [8388588, 23],
        [2097120, 21], [2097121, 21], [4194272, 22], [2097122, 21], [8388589, 23], [4194273, 22], [8388590, 23], [8388591, 23],
        [1048554, 20], [4194274, 22], [4194275, 22], [4194276, 22], [8388592, 23], [4194277, 22], [4194278, 22], [8388593, 23],
        [67108832, 26], [67108833, 26], [1048555, 20], [524273, 19], [4194279, 22], [8388594, 23], [4194280, 22], [33554412, 25],
        [67108834, 26], [67108835, 26], [67108836, 26], [134217694, 27], [134217695, 27], [67108837, 26], [16777201, 24], [33554413, 25],
        [524274, 19], [2097123, 21], [67108838, 26], [134217696, 27], [134217697, 27], [67108839, 26], [134217698, 27], [16777202, 24],
        [2097124, 21], [2097125, 21], [67108840, 26], [67108841, 26], [268435453, 28], [134217699, 27], [134217700, 27], [134217701, 27],
        [1048556, 20], [16777203, 24], [1048557, 20], [2097126, 21], [4194281, 22], [2097127, 21], [2097128, 21], [8388595, 23],
        [4194282, 22], [4194283, 22], [33554414, 25], [33554415, 25], [16777204, 24], [16777205, 24], [67108842, 26], [8388596, 23],
        [67108843, 26], [134217702, 27], [67108844, 26], [67108845, 26], [134217703, 27], [134217704, 27], [134217705, 27], [134217706, 27],
        [134217707, 27], [268435454, 28], [134217708, 27], [134217709, 27], [134217710, 27], [134217711, 27], [134217712, 27], [67108846, 26],
        [1073741823, 30],
    ];

    private const int ERROR_INVALID = 513;

    private const int ERROR_EOS = 514;

    /**
     * @var array<int, int>
     */
    private static array $encodeTable = [];

    /**
     * @var list<int>|null
     */
    private static ?array $byteTable = null;

    /**
     * @var list<string>
     */
    private static array $emitList = [''];

    /**
     * @var array<int, true>
     */
    private static array $paddingNodes = [];

    /**
     * @var array<string, string>
     */
    private static array $encodeCache = [];

    /**
     * @var array<string, string>
     */
    private static array $decodeCache = [];

    private static int $decodeCacheBytes = 0;

    private const int CACHE_LIMIT = 4096;

    private const int CACHE_MAX_INPUT = 128;

    private const int DECODE_CACHE_LIMIT = 1024;

    public const int DECODE_CACHE_MAX_INPUT = 4096;

    private const int DECODE_CACHE_MAX_BYTES = 524288;

    public static function encode(string $data): string
    {
        $length = \strlen($data);
        if ($length === 0) {
            return '';
        }
        if ($length <= self::CACHE_MAX_INPUT) {
            $cached = self::$encodeCache[$data] ?? null;
            if ($cached !== null) {
                return $cached;
            }
        }
        if (self::$encodeTable === []) {
            self::initEncode();
        }
        $table = self::$encodeTable;
        $buffer = 0;
        $bits = 0;
        $output = '';
        for ($i = 0; $i < $length; $i++) {
            $entry = $table[ord($data[$i])];
            $codeLength = $entry >> 32;
            $buffer = ($buffer << $codeLength) | ($entry & 0xFFFFFFFF);
            $bits += $codeLength;
            while ($bits >= 8) {
                $bits -= 8;
                $output .= chr(($buffer >> $bits) & 0xFF);
            }
            $buffer &= (1 << $bits) - 1;
        }
        if ($bits > 0) {
            $padding = 8 - $bits;
            $output .= chr((($buffer << $padding) | ((1 << $padding) - 1)) & 0xFF);
        }
        if ($length <= self::CACHE_MAX_INPUT) {
            if (\count(self::$encodeCache) >= self::CACHE_LIMIT) {
                self::$encodeCache = [];
            }
            self::$encodeCache[$data] = $output;
        }

        return $output;
    }

    public static function decode(string $data): string
    {
        $dataLength = \strlen($data);
        if ($dataLength === 0) {
            return '';
        }

        $cacheable = $dataLength <= self::DECODE_CACHE_MAX_INPUT;

        if ($cacheable) {
            $cached = self::$decodeCache[$data] ?? null;
            if ($cached !== null) {
                return $cached;
            }
        }

        $output = self::decodeBytes($data, 0, $dataLength);

        if ($cacheable) {
            $entryBytes = $dataLength + \strlen($output);

            if ($entryBytes <= self::DECODE_CACHE_MAX_BYTES) {
                while (
                    self::$decodeCache !== []
                    && (
                        \count(self::$decodeCache) >= self::DECODE_CACHE_LIMIT
                        || self::$decodeCacheBytes + $entryBytes > self::DECODE_CACHE_MAX_BYTES
                    )
                ) {
                    foreach (self::$decodeCache as $oldKey => $oldValue) {
                        self::$decodeCacheBytes -= \strlen((string) $oldKey) + \strlen($oldValue);
                        unset(self::$decodeCache[$oldKey]);

                        break;
                    }
                }

                if (self::$decodeCacheBytes < 0) {
                    self::$decodeCacheBytes = 0;
                }

                self::$decodeCache[$data] = $output;
                self::$decodeCacheBytes += $entryBytes;
            }
        }

        return $output;
    }

    public static function decodeSlice(string $data, int $offset, int $length): string
    {
        if ($length === 0) {
            return '';
        }
        if ($offset < 0 || $length < 0 || $offset + $length > \strlen($data)) {
            throw new \InvalidArgumentException('Huffman slice is out of range');
        }

        if ($length <= self::DECODE_CACHE_MAX_INPUT) {
            return self::decode(\substr($data, $offset, $length));
        }

        return self::decodeBytes($data, $offset, $length);
    }

    private static function decodeBytes(string $data, int $offset, int $length): string
    {
        $table = self::$byteTable ?? self::init();
        $emitList = self::$emitList;
        $node = 0;
        $output = '';
        $end = $offset + $length;

        for ($i = $offset; $i < $end; $i++) {
            $entry = $table[($node << 8) | \ord($data[$i])];
            $node = $entry & 0x3FF;

            if ($node > 512) {
                throw new CompressionException(
                    $node === self::ERROR_EOS
                        ? 'EOS symbol is not allowed in Huffman data'
                        : 'Invalid Huffman code',
                );
            }

            $output .= $emitList[$entry >> 10];
        }

        if ($node !== 0 && !isset(self::$paddingNodes[$node])) {
            throw new CompressionException('Invalid Huffman padding');
        }

        return $output;
    }

    private static function initEncode(): void
    {
        $table = [];
        foreach (self::TABLE as $symbol => [$code, $codeLength]) {
            $table[$symbol] = $code | ($codeLength << 32);
        }
        self::$encodeTable = $table;
    }

    /**
     * @return list<int>
     */
    private static function init(): array
    {
        $child0 = [-1];
        $child1 = [-1];
        $symbol = [-1];
        foreach (self::TABLE as $sym => [$code, $codeLength]) {
            $node = 0;
            for ($bit = $codeLength - 1; $bit >= 0; $bit--) {
                $isOne = (($code >> $bit) & 1) === 1;
                if ($isOne) {
                    if ($child1[$node] === -1) {
                        $next = count($child0);
                        $child0[$next] = -1;
                        $child1[$next] = -1;
                        $symbol[$next] = -1;
                        $child1[$node] = $next;
                    }
                    $node = $child1[$node];
                } else {
                    if ($child0[$node] === -1) {
                        $next = count($child0);
                        $child0[$next] = -1;
                        $child1[$next] = -1;
                        $symbol[$next] = -1;
                        $child0[$node] = $next;
                    }
                    $node = $child0[$node];
                }
            }
            $symbol[$node] = $sym;
        }

        $paddingNodes = [];
        $paddingNode = 0;
        for ($depth = 1; $depth <= 7; $depth++) {
            $paddingNode = $child1[$paddingNode] ?? -1;
            if ($paddingNode < 0 || ($symbol[$paddingNode] ?? -1) >= 0) {
                break;
            }
            $paddingNodes[$paddingNode] = true;
        }

        $nibble = [];
        $nodeCount = count($child0);
        for ($start = 0; $start < $nodeCount; $start++) {
            for ($nib = 0; $nib < 16; $nib++) {
                $node = $start;
                $emitted = 0;
                $bitsAfter = 0;
                $allOnesAfter = 1;
                $error = 0;
                for ($bit = 3; $bit >= 0; $bit--) {
                    $isOne = (($nib >> $bit) & 1) === 1;
                    $node = $isOne ? $child1[$node] : $child0[$node];
                    if ($node < 0) {
                        $error = 257;
                        break;
                    }
                    if ($emitted === 0) {
                        $leaf = $symbol[$node];
                        if ($leaf >= 0) {
                            if ($leaf === self::EOS) {
                                $error = 258;
                                break;
                            }
                            if ($leaf > 0xFF) {
                                $error = 257;
                                break;
                            }
                            $emitted = $leaf + 1;
                            $bitsAfter = 0;
                            $allOnesAfter = 1;
                            $node = 0;
                        }
                    } else {
                        $bitsAfter++;
                        if (!$isOne) {
                            $allOnesAfter = 0;
                        }
                    }
                }
                if ($error !== 0) {
                    $nibble[($start << 4) | $nib] = $error << 10;
                } else {
                    $nibble[($start << 4) | $nib] = $node
                        | ($emitted << 10)
                        | ($bitsAfter << 19)
                        | ($allOnesAfter << 21);
                }
            }
        }

        $byteTable = [];
        $emitList = [''];
        $emitIndex = ['' => 0];
        for ($start = 0; $start < $nodeCount; $start++) {
            for ($byte = 0; $byte < 256; $byte++) {
                $entry1 = $nibble[($start << 4) | ($byte >> 4)];
                $symbol1 = ($entry1 >> 10) & 0x1FF;
                if ($symbol1 > 256) {
                    $byteTable[] = $symbol1 === 258 ? self::ERROR_EOS : self::ERROR_INVALID;
                    continue;
                }
                $node1 = $entry1 & 0x3FF;
                $low = $byte & 0xF;
                $entry2 = $nibble[($node1 << 4) | $low];
                $symbol2 = ($entry2 >> 10) & 0x1FF;
                if ($symbol2 > 256) {
                    $byteTable[] = $symbol2 === 258 ? self::ERROR_EOS : self::ERROR_INVALID;
                    continue;
                }

                $emitted = '';
                if ($symbol1 !== 0) {
                    $emitted .= chr($symbol1 - 1);
                }
                if ($symbol2 !== 0) {
                    $emitted .= chr($symbol2 - 1);
                }

                $emit = $emitIndex[$emitted] ?? null;
                if ($emit === null) {
                    $emit = count($emitList);
                    $emitIndex[$emitted] = $emit;
                    $emitList[] = $emitted;
                }

                $byteTable[] = ($entry2 & 0x3FF) | ($emit << 10);
            }
        }

        self::$byteTable = $byteTable;
        self::$emitList = $emitList;
        self::$paddingNodes = $paddingNodes;

        return $byteTable;
    }
}
