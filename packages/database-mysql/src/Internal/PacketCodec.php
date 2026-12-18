<?php

declare(strict_types=1);

namespace Renesans\Database\Mysql\Internal;

use InvalidArgumentException;

final class PacketCodec
{
    private function __construct()
    {
    }

    public static function encodeFrame(string $payload, int $sequence): string
    {
        $length = strlen($payload);

        if ($length > Protocol::MAX_PACKET_LENGTH) {
            throw new InvalidArgumentException('MySQL packet payload exceeds maximum length');
        }

        return substr(pack('V', $length), 0, 3) . chr($sequence & 0xFF) . $payload;
    }

    /**
     * @return list<string>
     */
    public static function encodePackets(string $payload, int &$sequence): array
    {
        $frames = [];
        $length = strlen($payload);
        $offset = 0;

        do {
            $chunk = substr($payload, $offset, Protocol::MAX_PACKET_LENGTH);
            $frames[] = self::encodeFrame($chunk, $sequence);
            $sequence = ($sequence + 1) & 0xFF;
            $offset += strlen($chunk);
        } while ($offset < $length);

        if ($length > 0 && $length % Protocol::MAX_PACKET_LENGTH === 0) {
            $frames[] = self::encodeFrame('', $sequence);
            $sequence = ($sequence + 1) & 0xFF;
        }

        return $frames;
    }

    /**
     * @return array{length: int, sequence: int}
     */
    public static function decodeFrameHeader(string $header): array
    {
        if (strlen($header) !== 4) {
            throw new ProtocolException('MySQL packet header must be 4 bytes');
        }

        $length = ord($header[0]) | (ord($header[1]) << 8) | (ord($header[2]) << 16);

        return [
            'length' => $length,
            'sequence' => ord($header[3]),
        ];
    }

    public static function encodeLenencInt(int $value): string
    {
        if ($value < 0) {
            throw new InvalidArgumentException('Length-encoded integer cannot be negative');
        }

        if ($value < 0xFB) {
            return chr($value);
        }

        if ($value <= 0xFFFF) {
            return "\xFC" . pack('v', $value);
        }

        if ($value <= 0xFFFFFF) {
            return "\xFD" . substr(pack('V', $value), 0, 3);
        }

        return "\xFE" . pack('P', $value);
    }

    public static function encodeLenencString(string $value): string
    {
        return self::encodeLenencInt(strlen($value)) . $value;
    }

    public static function readLenencInt(string $data, int &$offset): int
    {
        if ($offset >= strlen($data)) {
            throw new ProtocolException('Unexpected end of packet while reading length-encoded integer');
        }

        $first = ord($data[$offset]);

        if ($first < 0xFB) {
            $offset++;

            return $first;
        }

        if ($first === 0xFB || $first === 0xFF) {
            throw new ProtocolException('Unexpected NULL or invalid marker in length-encoded integer');
        }

        if ($first === 0xFC) {
            $bytes = 2;
        } elseif ($first === 0xFD) {
            $bytes = 3;
        } else {
            $bytes = 8;
        }
        $offset++;

        if ($offset + $bytes > strlen($data)) {
            throw new ProtocolException('Unexpected end of packet while reading length-encoded integer');
        }

        $value = match ($bytes) {
            2 => (int) self::unpackValue('v', $data, $offset),
            3 => (int) self::unpackValue('V', $data . "\x00", $offset) & 0xFFFFFF,
            default => self::unpackUint64At($data, $offset),
        };
        $offset += $bytes;

        return $value;
    }

    public static function readLenencString(string $data, int &$offset): ?string
    {
        if ($offset >= strlen($data)) {
            throw new ProtocolException('Unexpected end of packet while reading length-encoded string');
        }

        if (ord($data[$offset]) === 0xFB) {
            $offset++;

            return null;
        }

        $length = self::readLenencInt($data, $offset);

        if ($offset + $length > strlen($data)) {
            throw new ProtocolException('Unexpected end of packet while reading length-encoded string');
        }

        $value = substr($data, $offset, $length);
        $offset += $length;

        return $value;
    }

    public static function readNulTerminatedString(string $data, int &$offset): string
    {
        $end = strpos($data, "\x00", $offset);

        if ($end === false) {
            throw new ProtocolException('Missing NUL terminator in MySQL packet');
        }

        $value = substr($data, $offset, $end - $offset);
        $offset = $end + 1;

        return $value;
    }

    public static function unpackUint64(string $bytes): int
    {
        return self::unpackUint64At($bytes, 0);
    }

    public static function unpackUint64At(string $bytes, int $offset): int
    {
        $parts = unpack('Vlow/Vhigh', $bytes, $offset);
        if ($parts === false) {
            throw new ProtocolException('Failed to unpack uint64');
        }
        $high = (int) $parts['high'];
        $low = (int) $parts['low'];

        if ($high > 0x7FFFFFFF) {
            return -((~$low & 0xFFFFFFFF) + ((~$high & 0xFFFFFFFF) << 32) + 1);
        }

        return ($high << 32) | $low;
    }

    public static function readUnsignedShort(string $data, int &$offset): int
    {
        if ($offset + 2 > strlen($data)) {
            throw new ProtocolException('Unexpected end of packet while reading uint16');
        }

        $value = (int) self::unpackValue('v', $data, $offset);
        $offset += 2;

        return $value;
    }

    public static function readUnsignedInt(string $data, int &$offset): int
    {
        if ($offset + 4 > strlen($data)) {
            throw new ProtocolException('Unexpected end of packet while reading uint32');
        }

        $value = (int) self::unpackValue('V', $data, $offset);
        $offset += 4;

        return $value;
    }

    private static function unpackValue(string $format, string $data, int $offset = 0): int|float
    {
        $unpacked = unpack($format, $data, $offset);
        if ($unpacked === false || !isset($unpacked[1])) {
            throw new ProtocolException('Failed to unpack packet value');
        }

        return $unpacked[1];
    }
}
