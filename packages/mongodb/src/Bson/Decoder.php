<?php

declare(strict_types=1);

namespace Renesans\MongoDb\Bson;

use DateTimeImmutable;
use DateTimeZone;
use Renesans\MongoDb\Exception\MongoException;

final class Decoder
{
    private static ?DateTimeZone $utc = null;

    /**
     * @return array<string, mixed>
     */
    public static function decodeDocument(string $bytes): array
    {
        $total = \strlen($bytes);

        if ($total < 5) {
            throw new MongoException('BSON document is too short');
        }

        return self::decodeDocumentAt($bytes, 0, $total);
    }

    /**
     * @return array<string, mixed>
     */
    public static function decodeDocumentAt(string $bytes, int $offset, int $length, int $depth = 0): array
    {
        if ($length < 5) {
            throw new MongoException('BSON document is too short');
        }

        if ($offset < 0 || $offset + $length > \strlen($bytes)) {
            throw new MongoException('BSON document exceeds buffer bounds');
        }

        $end = $offset + $length;
        $declared = self::readUint32($bytes, $offset, $end);

        if ($declared !== $length) {
            throw new MongoException(
                \sprintf('BSON document length mismatch: declared %d, actual %d', $declared, $length),
            );
        }

        if ($bytes[$end - 1] !== "\0") {
            throw new MongoException('BSON document is missing its terminator');
        }

        return self::decodeElements($bytes, $offset + 4, $end - 1, $depth);
    }

    /**
     * @return array<string, mixed>
     */
    private static function decodeElements(string $bytes, int $offset, int $limit, int $depth = 0): array
    {
        if ($depth > Encoder::MAX_DEPTH) {
            throw new MongoException('BSON document exceeds maximum nesting depth');
        }

        $document = [];

        while ($offset < $limit) {
            $type = \ord($bytes[$offset]);
            $offset++;

            $key = self::readCstring($bytes, $offset, $limit);

            $document[$key] = match ($type) {
                0x01 => self::decodeDouble($bytes, $offset, $limit),
                0x02 => self::decodeString($bytes, $offset, $limit),
                0x03 => self::decodeDocumentValue($bytes, $offset, $limit, $depth + 1),
                0x04 => self::decodeListValue($bytes, $offset, $limit, $depth + 1),
                0x05 => self::decodeBinary($bytes, $offset, $limit),
                0x06 => null,
                0x07 => self::decodeObjectId($bytes, $offset, $limit),
                0x08 => self::decodeBool($bytes, $offset, $limit),
                0x09 => self::decodeDateTime($bytes, $offset, $limit),
                0x0A => null,
                0x0B => self::decodeRegex($bytes, $offset, $limit),
                0x0C => self::decodeDBPointer($bytes, $offset, $limit),
                0x0D => new JavaScript(self::decodeString($bytes, $offset, $limit)),
                0x0E => new Symbol(self::decodeString($bytes, $offset, $limit)),
                0x0F => self::decodeJavaScriptWithScope($bytes, $offset, $limit, $depth + 1),
                0x10 => self::decodeInt32($bytes, $offset, $limit),
                0x11 => self::decodeTimestamp($bytes, $offset, $limit),
                0x12 => self::decodeInt64($bytes, $offset, $limit),
                0x13 => self::decodeDecimal128($bytes, $offset, $limit),
                0x7F => new MaxKey(),
                0xFF => new MinKey(),
                default => throw new MongoException(\sprintf('Unsupported BSON type 0x%02X', $type)),
            };
        }

        if ($offset !== $limit) {
            throw new MongoException('BSON document element overflows its bounds');
        }

        return $document;
    }

    /**
     * @return list<mixed>
     */
    /**
     * @return list<mixed>
     */
    private static function decodeListValue(string $bytes, int &$offset, int $limit, int $depth = 0): array
    {
        /** @var array<array-key, mixed> $value */
        $value = self::decodeDocumentValue($bytes, $offset, $limit, $depth);

        return \array_is_list($value) ? $value : \array_values($value);
    }

    private static function decodeDouble(string $bytes, int &$offset, int $limit): float
    {
        self::assertBounds($offset, 8, $limit);
        $value = \unpack('e', $bytes, $offset);

        if ($value === false) {
            throw new MongoException('Failed to decode BSON double');
        }

        $offset += 8;

        return $value[1];
    }

    private static function decodeString(string $bytes, int &$offset, int $limit): string
    {
        self::assertBounds($offset, 4, $limit);
        $lengthParts = \unpack('V', $bytes, $offset);

        if ($lengthParts === false) {
            throw new MongoException('Failed to decode BSON string length');
        }

        $length = (int) $lengthParts[1];
        $offset += 4;

        if ($length < 1) {
            throw new MongoException('BSON string length must be at least 1');
        }

        if ($offset + $length > $limit) {
            throw new MongoException('BSON string exceeds document bounds');
        }

        if ($bytes[$offset + $length - 1] !== "\0") {
            throw new MongoException('BSON string is not null-terminated');
        }

        $value = \substr($bytes, $offset, $length - 1);
        $offset += $length;

        return $value;
    }

    /**
     * @return array<string, mixed>
     */
    private static function decodeDocumentValue(string $bytes, int &$offset, int $limit, int $depth = 0): array
    {
        self::assertBounds($offset, 4, $limit);
        $lengthParts = \unpack('V', $bytes, $offset);

        if ($lengthParts === false) {
            throw new MongoException('Failed to decode BSON document length');
        }

        $length = (int) $lengthParts[1];

        if ($length < 5) {
            throw new MongoException('Embedded BSON document is too short');
        }

        $end = $offset + $length;

        if ($end > $limit) {
            throw new MongoException('Embedded BSON document exceeds parent bounds');
        }

        if ($bytes[$end - 1] !== "\0") {
            throw new MongoException('BSON document is missing its terminator');
        }

        $document = self::decodeElements($bytes, $offset + 4, $end - 1, $depth);
        $offset = $end;

        return $document;
    }

    private static function decodeBinary(string $bytes, int &$offset, int $limit): Binary
    {
        self::assertBounds($offset, 4, $limit);
        $lengthParts = \unpack('V', $bytes, $offset);

        if ($lengthParts === false) {
            throw new MongoException('Failed to decode BSON binary length');
        }

        $length = (int) $lengthParts[1];
        $offset += 4;

        if ($offset + 1 + $length > $limit) {
            throw new MongoException('BSON binary value exceeds document bounds');
        }

        $subtype = \ord($bytes[$offset]);
        $offset++;
        $value = \substr($bytes, $offset, $length);
        $offset += $length;

        return new Binary($value, $subtype);
    }

    private static function decodeDecimal128(string $bytes, int &$offset, int $limit): Decimal128
    {
        self::assertBounds($offset, 16, $limit);
        $value = \substr($bytes, $offset, 16);
        $offset += 16;

        return new Decimal128($value);
    }

    private static function decodeDBPointer(string $bytes, int &$offset, int $limit): DBPointer
    {
        $namespace = self::readCstring($bytes, $offset, $limit);
        $id = self::decodeObjectId($bytes, $offset, $limit);

        return new DBPointer($namespace, $id);
    }

    private static function decodeJavaScriptWithScope(string $bytes, int &$offset, int $limit, int $depth): JavaScript
    {
        self::assertBounds($offset, 4, $limit);
        $totalParts = \unpack('V', $bytes, $offset);

        if ($totalParts === false) {
            throw new MongoException('Failed to decode BSON JavaScript scope length');
        }

        $total = (int) $totalParts[1];
        $start = $offset + 4;
        $end = $start + $total - 4;

        if ($total < 4 || $end > $limit) {
            throw new MongoException('BSON JavaScript scope exceeds document bounds');
        }

        $cursor = $start;
        $code = self::decodeString($bytes, $cursor, $end);
        self::assertBounds($cursor, 4, $end);
        $scopeLengthParts = \unpack('V', $bytes, $cursor);

        if ($scopeLengthParts === false) {
            throw new MongoException('Failed to decode BSON JavaScript scope document length');
        }

        $scopeLength = (int) $scopeLengthParts[1];

        if ($scopeLength < 5 || $cursor + $scopeLength > $end) {
            throw new MongoException('Invalid BSON JavaScript scope document');
        }

        $scope = self::decodeDocumentAt($bytes, $cursor, $scopeLength, $depth);
        $cursor += $scopeLength;

        if ($cursor !== $end) {
            throw new MongoException('BSON JavaScript scope has trailing data');
        }

        $offset = $end;

        return new JavaScript($code, $scope);
    }

    private static function decodeObjectId(string $bytes, int &$offset, int $limit): ObjectId
    {
        self::assertBounds($offset, 12, $limit);
        $value = new ObjectId(\substr($bytes, $offset, 12));
        $offset += 12;

        return $value;
    }

    private static function decodeBool(string $bytes, int &$offset, int $limit): bool
    {
        self::assertBounds($offset, 1, $limit);
        $byte = \ord($bytes[$offset]);
        $offset++;

        if ($byte !== 0 && $byte !== 1) {
            throw new MongoException('Invalid BSON boolean value');
        }

        return $byte === 1;
    }

    private static function decodeDateTime(string $bytes, int &$offset, int $limit): DateTimeImmutable
    {
        self::assertBounds($offset, 8, $limit);
        $milliseconds = self::unpackInt64($bytes, $offset);
        $offset += 8;
        $seconds = \intdiv($milliseconds, 1000);
        $remainder = $milliseconds % 1000;

        if ($remainder < 0) {
            $remainder += 1000;
            $seconds--;
        }

        $text = \sprintf('%d.%06d', $seconds, $remainder * 1000);
        self::$utc ??= new DateTimeZone('UTC');
        $date = DateTimeImmutable::createFromFormat('U.u', $text, self::$utc);

        if ($date === false) {
            throw new MongoException('Failed to decode BSON datetime');
        }

        return $date->setTimezone(self::$utc);
    }

    private static function decodeRegex(string $bytes, int &$offset, int $limit): Regex
    {
        $pattern = self::readCstring($bytes, $offset, $limit);
        $options = self::readCstring($bytes, $offset, $limit);

        return new Regex($pattern, $options);
    }

    private static function decodeInt32(string $bytes, int &$offset, int $limit): int
    {
        self::assertBounds($offset, 4, $limit);
        $value = \unpack('V', $bytes, $offset);

        if ($value === false) {
            throw new MongoException('Failed to decode BSON uint32');
        }

        $raw = $value[1];
        $offset += 4;

        return $raw >= 0x80000000 ? $raw - 0x100000000 : $raw;
    }

    private static function decodeTimestamp(string $bytes, int &$offset, int $limit): Timestamp
    {
        self::assertBounds($offset, 8, $limit);
        $parts = \unpack('Vincrement/Vtimestamp', $bytes, $offset);

        if ($parts === false) {
            throw new MongoException('Failed to decode BSON timestamp');
        }

        $offset += 8;

        return new Timestamp((int) $parts['timestamp'], (int) $parts['increment']);
    }

    private static function decodeInt64(string $bytes, int &$offset, int $limit): int
    {
        self::assertBounds($offset, 8, $limit);
        $value = self::unpackInt64($bytes, $offset);
        $offset += 8;

        return $value;
    }

    private static function readCstring(string $bytes, int &$offset, int $limit): string
    {
        if ($offset >= $limit) {
            throw new MongoException('BSON cstring is truncated');
        }

        $position = \strpos($bytes, "\0", $offset);

        if ($position === false || $position >= $limit) {
            throw new MongoException('BSON cstring is not null-terminated within document bounds');
        }

        $value = \substr($bytes, $offset, $position - $offset);
        $offset = $position + 1;

        return $value;
    }

    private static function readUint32(string $bytes, int $offset, int $limit): int
    {
        self::assertBounds($offset, 4, $limit);
        $value = \unpack('V', $bytes, $offset);

        if ($value === false) {
            throw new MongoException('Failed to decode BSON uint32');
        }

        return $value[1];
    }

    private static function unpackInt64(string $bytes, int $offset): int
    {
        $value = \unpack('P', $bytes, $offset);

        if ($value === false) {
            throw new MongoException('Failed to decode BSON int64');
        }

        return $value[1];
    }

    private static function assertBounds(int $offset, int $length, int $limit): void
    {
        if ($length < 0 || $offset + $length > $limit) {
            throw new MongoException('BSON value exceeds document bounds');
        }
    }
}
