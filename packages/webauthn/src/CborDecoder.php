<?php

declare(strict_types=1);

namespace Renesans\WebAuthn;

final class CborDecoder
{
    private const ASCII = "\x00\x01\x02\x03\x04\x05\x06\x07\x08\x09\x0a\x0b\x0c\x0d\x0e\x0f\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1a\x1b\x1c\x1d\x1e\x1f\x20\x21\x22\x23\x24\x25\x26\x27\x28\x29\x2a\x2b\x2c\x2d\x2e\x2f\x30\x31\x32\x33\x34\x35\x36\x37\x38\x39\x3a\x3b\x3c\x3d\x3e\x3f\x40\x41\x42\x43\x44\x45\x46\x47\x48\x49\x4a\x4b\x4c\x4d\x4e\x4f\x50\x51\x52\x53\x54\x55\x56\x57\x58\x59\x5a\x5b\x5c\x5d\x5e\x5f\x60\x61\x62\x63\x64\x65\x66\x67\x68\x69\x6a\x6b\x6c\x6d\x6e\x6f\x70\x71\x72\x73\x74\x75\x76\x77\x78\x79\x7a\x7b\x7c\x7d\x7e\x7f";

    public function __construct(
        private readonly int $maxDepth = 64,
        private readonly int $maxBytes = 1048576,
        private readonly bool $preserveTags = false,
    ) {
        if ($this->maxDepth < 1) {
            throw new CborException('CBOR maxDepth must be at least 1.');
        }

        if ($this->maxBytes < 1) {
            throw new CborException('CBOR maxBytes must be at least 1.');
        }
    }

    public function decode(string $data): mixed
    {
        $decoded = $this->decodeAt($data, 0);

        if ($decoded['offset'] !== strlen($data)) {
            throw new InvalidCborException('Trailing bytes after CBOR value.');
        }

        return $decoded['value'];
    }

    /**
     * @return array{value: mixed, offset: int}
     */
    public function decodeAt(string $data, int $offset = 0): array
    {
        $length = strlen($data);

        if ($length > $this->maxBytes) {
            throw new InvalidCborException('CBOR input exceeds the maximum allowed size.');
        }

        if ($offset < 0 || $offset >= $length) {
            throw new InvalidCborException('CBOR offset is out of range or input is empty.');
        }

        $value = $this->decodeItem($data, $offset, 0, $length);

        return ['value' => $value, 'offset' => $offset];
    }

    private function decodeItem(string $data, int &$offset, int $depth, int $length): mixed
    {
        if ($depth > $this->maxDepth) {
            throw new InvalidCborException('CBOR nesting exceeds the maximum allowed depth.');
        }

        if ($offset >= $length) {
            throw new InvalidCborException('Unexpected end of CBOR data.');
        }

        $initial = ord($data[$offset]);
        $offset++;
        $major = $initial >> 5;
        $additional = $initial & 0x1f;

        if ($major === 0) {
            if ($additional < 24) {
                return $additional;
            }

            if ($additional === 31) {
                throw new InvalidCborException('Indefinite length is not valid for unsigned integers.');
            }

            return $this->readArgument($data, $offset, $length, $additional);
        }

        if ($major === 1) {
            if ($additional < 24) {
                return ~$additional;
            }

            if ($additional === 31) {
                throw new InvalidCborException('Indefinite length is not valid for negative integers.');
            }

            return ~$this->readArgument($data, $offset, $length, $additional);
        }

        if ($major === 2) {
            return $this->decodeString($data, $offset, $length, $additional, false);
        }

        if ($major === 3) {
            return $this->decodeString($data, $offset, $length, $additional, true);
        }

        if ($major === 4) {
            return $this->decodeArray($data, $offset, $depth, $length, $additional);
        }

        if ($major === 5) {
            return $this->decodeMap($data, $offset, $depth, $length, $additional);
        }

        if ($major === 6) {
            return $this->decodeTag($data, $offset, $depth, $length, $additional);
        }

        return $this->decodeSimple($data, $offset, $length, $additional);
    }

    private function decodeString(
        string $data,
        int &$offset,
        int $length,
        int $additional,
        bool $text,
    ): string {
        if ($additional < 24) {
            $stringLength = $additional;

            if ($stringLength > $length - $offset) {
                throw new InvalidCborException('Unexpected end of CBOR data.');
            }

            $result = substr($data, $offset, $stringLength);
            $offset += $stringLength;
        } elseif ($additional === 31) {
            $result = '';
            $expectedMajor = $text ? 3 : 2;

            while (true) {
                if ($offset >= $length) {
                    throw new InvalidCborException('Truncated indefinite-length CBOR string.');
                }

                $chunkInitial = ord($data[$offset]);

                if ($chunkInitial === 0xff) {
                    $offset++;

                    break;
                }

                $offset++;

                if (($chunkInitial >> 5) !== $expectedMajor) {
                    throw new InvalidCborException('Indefinite-length CBOR string contains a chunk of the wrong type.');
                }

                $chunkAdditional = $chunkInitial & 0x1f;

                if ($chunkAdditional === 31) {
                    throw new InvalidCborException('Nested indefinite-length CBOR string chunks are not allowed.');
                }

                $chunkLength = $chunkAdditional < 24
                    ? $chunkAdditional
                    : $this->readArgument($data, $offset, $length, $chunkAdditional);

                if ($chunkLength > $length - $offset) {
                    throw new InvalidCborException('Unexpected end of CBOR data.');
                }

                $result .= substr($data, $offset, $chunkLength);
                $offset += $chunkLength;
            }
        } else {
            $stringLength = $this->readArgument($data, $offset, $length, $additional);

            if ($stringLength > $length - $offset) {
                throw new InvalidCborException('Unexpected end of CBOR data.');
            }

            $result = substr($data, $offset, $stringLength);
            $offset += $stringLength;
        }

        if ($text && strspn($result, self::ASCII) !== strlen($result) && preg_match('//u', $result) !== 1) {
            throw new InvalidCborException('CBOR text string is not valid UTF-8.');
        }

        return $result;
    }

    /**
     * @return list<mixed>
     */
    private function decodeArray(
        string $data,
        int &$offset,
        int $depth,
        int $length,
        int $additional,
    ): array {
        $values = [];

        if ($additional === 31) {
            while (true) {
                if ($offset >= $length) {
                    throw new InvalidCborException('Truncated indefinite-length CBOR array.');
                }

                if (ord($data[$offset]) === 0xff) {
                    $offset++;

                    break;
                }

                $values[] = $this->decodeItem($data, $offset, $depth + 1, $length);
            }

            return $values;
        }

        $count = $additional < 24
            ? $additional
            : $this->readArgument($data, $offset, $length, $additional);

        if ($count > $length - $offset) {
            throw new InvalidCborException('CBOR array length exceeds available input.');
        }

        for ($index = 0; $index < $count; $index++) {
            $values[] = $this->decodeItem($data, $offset, $depth + 1, $length);
        }

        return $values;
    }

    /**
     * @return array<int|string, mixed>
     */
    private function decodeMap(
        string $data,
        int &$offset,
        int $depth,
        int $length,
        int $additional,
    ): array {
        $map = [];
        $indefinite = $additional === 31;

        if ($indefinite) {
            while (true) {
                if ($offset >= $length) {
                    throw new InvalidCborException('Truncated indefinite-length CBOR map.');
                }

                if (ord($data[$offset]) === 0xff) {
                    $offset++;

                    break;
                }

                $key = $this->decodeItem($data, $offset, $depth + 1, $length);

                if (!is_int($key) && !is_string($key)) {
                    throw new InvalidCborException('CBOR map keys must be integers or text strings.');
                }

                if (array_key_exists($key, $map)) {
                    throw new InvalidCborException('Duplicate CBOR map key: ' . $key . '.');
                }

                $map[$key] = $this->decodeItem($data, $offset, $depth + 1, $length);
            }

            return $map;
        }

        $count = $additional < 24
            ? $additional
            : $this->readArgument($data, $offset, $length, $additional);

        if ($count > intdiv($length - $offset, 2)) {
            throw new InvalidCborException('CBOR map length exceeds available input.');
        }

        for ($index = 0; $index < $count; $index++) {
            $key = $this->decodeItem($data, $offset, $depth + 1, $length);

            if (!is_int($key) && !is_string($key)) {
                throw new InvalidCborException('CBOR map keys must be integers or text strings.');
            }

            if (array_key_exists($key, $map)) {
                throw new InvalidCborException('Duplicate CBOR map key: ' . $key . '.');
            }

            $map[$key] = $this->decodeItem($data, $offset, $depth + 1, $length);
        }

        return $map;
    }

    private function decodeTag(
        string $data,
        int &$offset,
        int $depth,
        int $length,
        int $additional,
    ): mixed {
        if ($additional === 31) {
            throw new InvalidCborException('Indefinite length is not valid for CBOR tags.');
        }

        $tag = $additional < 24
            ? $additional
            : $this->readArgument($data, $offset, $length, $additional);
        $value = $this->decodeItem($data, $offset, $depth + 1, $length);

        if ($this->preserveTags) {
            return new CborTaggedValue($tag, $value);
        }

        return $value;
    }

    private function decodeSimple(string $data, int &$offset, int $length, int $additional): mixed
    {
        if ($additional === 31) {
            throw new InvalidCborException('Unexpected CBOR break code.');
        }

        if ($additional < 20) {
            throw new InvalidCborException('Unsupported CBOR simple value: ' . $additional . '.');
        }

        if ($additional === 20) {
            return false;
        }

        if ($additional === 21) {
            return true;
        }

        if ($additional === 22 || $additional === 23) {
            return null;
        }

        if ($additional === 24) {
            $simple = $this->readByte($data, $offset, $length);

            if ($simple < 20) {
                throw new InvalidCborException('Unsupported CBOR simple value: ' . $simple . '.');
            }

            return match ($simple) {
                20 => false,
                21 => true,
                22, 23 => null,
                default => throw new InvalidCborException('Unsupported CBOR simple value: ' . $simple . '.'),
            };
        }

        if ($additional === 25) {
            if ($length - $offset < 2) {
                throw new InvalidCborException('Unexpected end of CBOR data.');
            }

            $parts = unpack('nvalue', $data, $offset);
            $offset += 2;

            return $this->decodeHalfFloat($parts === false ? 0 : (int) $parts['value']);
        }

        if ($additional === 26) {
            if ($length - $offset < 4) {
                throw new InvalidCborException('Unexpected end of CBOR data.');
            }

            $parts = unpack('Gvalue', $data, $offset);
            $offset += 4;
            $value = $parts === false ? NAN : (float) $parts['value'];

            if (!is_finite($value)) {
                throw new InvalidCborException('Non-finite CBOR floats are not supported.');
            }

            return $value;
        }

        if ($additional === 27) {
            if ($length - $offset < 8) {
                throw new InvalidCborException('Unexpected end of CBOR data.');
            }

            $parts = unpack('Evalue', $data, $offset);
            $offset += 8;
            $value = $parts === false ? NAN : (float) $parts['value'];

            if (!is_finite($value)) {
                throw new InvalidCborException('Non-finite CBOR floats are not supported.');
            }

            return $value;
        }

        throw new InvalidCborException('Invalid CBOR additional information value: ' . $additional . '.');
    }

    private function decodeHalfFloat(int $bits): float
    {
        $sign = ($bits & 0x8000) !== 0;
        $exponent = ($bits >> 10) & 0x1f;
        $fraction = $bits & 0x03ff;

        if ($exponent === 0x1f) {
            throw new InvalidCborException('Non-finite CBOR half-precision floats are not supported.');
        }

        if ($exponent === 0) {
            $value = $fraction * 2.0 ** -24;
        } else {
            $value = (1.0 + $fraction / 1024.0) * 2.0 ** ($exponent - 15);
        }

        return $sign ? -$value : $value;
    }

    private function readArgument(string $data, int &$offset, int $length, int $additional): int
    {
        if ($additional === 24) {
            if ($offset >= $length) {
                throw new InvalidCborException('Unexpected end of CBOR data.');
            }

            return ord($data[$offset++]);
        }

        if ($additional === 25) {
            if ($length - $offset < 2) {
                throw new InvalidCborException('Unexpected end of CBOR data.');
            }

            $parts = unpack('nvalue', $data, $offset);
            $offset += 2;

            return $parts === false ? 0 : (int) $parts['value'];
        }

        if ($additional === 26) {
            if ($length - $offset < 4) {
                throw new InvalidCborException('Unexpected end of CBOR data.');
            }

            $parts = unpack('Nvalue', $data, $offset);
            $offset += 4;

            return $parts === false ? 0 : (int) $parts['value'];
        }

        if ($additional === 27) {
            if ($length - $offset < 8) {
                throw new InvalidCborException('Unexpected end of CBOR data.');
            }

            $parts = unpack('N2', $data, $offset);
            $offset += 8;

            if ($parts === false) {
                throw new InvalidCborException('Unable to decode CBOR 64-bit integer.');
            }

            $high = (int) $parts[1];
            $low = (int) $parts[2];

            if ($high > 0x7fffffff) {
                throw new InvalidCborException('CBOR integer exceeds PHP_INT_MAX.');
            }

            return ($high << 32) | $low;
        }

        throw new InvalidCborException('Reserved or invalid CBOR additional information value: ' . $additional . '.');
    }

    private function readByte(string $data, int &$offset, int $length): int
    {
        if ($offset >= $length) {
            throw new InvalidCborException('Unexpected end of CBOR data.');
        }

        $value = ord($data[$offset]);
        $offset++;

        return $value;
    }
}
