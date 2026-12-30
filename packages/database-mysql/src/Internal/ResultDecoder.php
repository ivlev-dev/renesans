<?php

declare(strict_types=1);

namespace Renesans\Database\Mysql\Internal;

final class ResultDecoder
{
    private function __construct()
    {
    }

    /**
     * @param list<ColumnDefinition> $columns
     * @param list<string>|null $columnKeys
     * @return array<string, mixed>
     */
    public static function decodeTextRow(string $payload, array $columns, ?array $columnKeys = null): array
    {
        $offset = 0;
        $row = [];
        $columnKeys ??= self::uniqueColumnKeys($columns);

        foreach ($columns as $index => $column) {
            $raw = PacketCodec::readLenencString($payload, $offset);
            $row[$columnKeys[$index]] = self::decodeTextValue($raw, $column);
        }

        return $row;
    }

    /**
     * @param list<ColumnDefinition> $columns
     * @param list<string>|null $columnKeys
     * @return array<string, mixed>
     */
    public static function decodeBinaryRow(string $payload, array $columns, ?array $columnKeys = null): array
    {
        if ($payload === '' || ord($payload[0]) !== 0x00) {
            throw new ProtocolException('Invalid binary resultset row packet');
        }

        $offset = 1;
        $columnCount = count($columns);
        $bitmapLength = intdiv($columnCount + 7 + 2, 8);

        if ($offset + $bitmapLength > strlen($payload)) {
            throw new ProtocolException('Truncated binary resultset row null bitmap');
        }

        $bitmap = substr($payload, $offset, $bitmapLength);
        $offset += $bitmapLength;
        $row = [];
        $columnKeys ??= self::uniqueColumnKeys($columns);

        foreach ($columns as $index => $column) {
            $bit = $index + 2;
            $isNull = (ord($bitmap[intdiv($bit, 8)]) & (1 << ($bit % 8))) !== 0;

            if ($isNull) {
                $row[$columnKeys[$index]] = null;
                continue;
            }

            $row[$columnKeys[$index]] = self::decodeBinaryValue($payload, $offset, $column);
        }

        return $row;
    }

    /**
     * @param list<ColumnDefinition> $columns
     * @return list<string>
     */
    private static function uniqueColumnKeys(array $columns): array
    {
        $keys = [];
        $seen = [];

        foreach ($columns as $column) {
            $name = $column->name;
            $key = $name;

            if (isset($seen[$key])) {
                $suffix = 2;

                do {
                    $key = $name . '__' . $suffix;
                    $suffix++;
                } while (isset($seen[$key]));
            }

            $seen[$key] = true;
            $keys[] = $key;
        }

        return $keys;
    }

    private static function decodeTextValue(?string $raw, ColumnDefinition $column): mixed
    {
        if ($raw === null) {
            return null;
        }

        return match ($column->type) {
            Protocol::TYPE_TINY,
            Protocol::TYPE_SHORT,
            Protocol::TYPE_LONG,
            Protocol::TYPE_LONGLONG,
            Protocol::TYPE_INT24,
            Protocol::TYPE_YEAR => (int) $raw,
            Protocol::TYPE_FLOAT,
            Protocol::TYPE_DOUBLE => (float) $raw,
            default => $raw,
        };
    }

    private static function decodeBinaryValue(string $payload, int &$offset, ColumnDefinition $column): mixed
    {
        $length = strlen($payload);

        switch ($column->type) {
            case Protocol::TYPE_TINY:
                self::requireBytes($payload, $offset, 1);
                $value = ord($payload[$offset]);
                $offset++;

                if (!$column->isUnsigned() && $value >= 0x80) {
                    $value -= 0x100;
                }

                return $value;

            case Protocol::TYPE_SHORT:
                self::requireBytes($payload, $offset, 2);
                $value = (int) self::unpackValue('v', $payload, $offset);
                $offset += 2;

                if (!$column->isUnsigned() && $value >= 0x8000) {
                    $value -= 0x10000;
                }

                return $value;

            case Protocol::TYPE_YEAR:
                self::requireBytes($payload, $offset, 2);
                $value = (int) self::unpackValue('v', $payload, $offset);
                $offset += 2;

                return $value;

            case Protocol::TYPE_INT24:
                self::requireBytes($payload, $offset, 3);
                $value = ord($payload[$offset]) | (ord($payload[$offset + 1]) << 8) | (ord($payload[$offset + 2]) << 16);
                $offset += 3;

                if (!$column->isUnsigned() && $value >= 0x800000) {
                    $value -= 0x1000000;
                }

                return $value;

            case Protocol::TYPE_LONG:
                self::requireBytes($payload, $offset, 4);
                $value = (int) self::unpackValue('V', $payload, $offset);
                $offset += 4;

                if (!$column->isUnsigned() && $value >= 0x80000000) {
                    $value -= 0x100000000;
                }

                return $value;

            case Protocol::TYPE_LONGLONG:
                self::requireBytes($payload, $offset, 8);
                $value = PacketCodec::unpackUint64At($payload, $offset);
                $offset += 8;

                return $value;

            case Protocol::TYPE_FLOAT:
                self::requireBytes($payload, $offset, 4);
                $value = (float) self::unpackValue('g', $payload, $offset);
                $offset += 4;

                return $value;

            case Protocol::TYPE_DOUBLE:
                self::requireBytes($payload, $offset, 8);
                $value = (float) self::unpackValue('e', $payload, $offset);
                $offset += 8;

                return $value;

            case Protocol::TYPE_DATE:
                return self::decodeBinaryDate($payload, $offset);

            case Protocol::TYPE_DATETIME:
            case Protocol::TYPE_TIMESTAMP:
                return self::decodeBinaryDateTime($payload, $offset);

            case Protocol::TYPE_TIME:
                return self::decodeBinaryTime($payload, $offset);

            case Protocol::TYPE_NULL:
                return null;

            default:
                return PacketCodec::readLenencString($payload, $offset);
        }
    }

    private static function decodeBinaryDate(string $payload, int &$offset): string
    {
        self::requireBytes($payload, $offset, 1);
        $length = ord($payload[$offset]);
        $offset++;

        if ($length === 0) {
            return '0000-00-00';
        }

        self::requireBytes($payload, $offset, 4);
        $year = (int) self::unpackValue('v', substr($payload, $offset, 2));
        $month = ord($payload[$offset + 2]);
        $day = ord($payload[$offset + 3]);
        $offset += 4;

        return sprintf('%04d-%02d-%02d', $year, $month, $day);
    }

    private static function decodeBinaryDateTime(string $payload, int &$offset): string
    {
        self::requireBytes($payload, $offset, 1);
        $length = ord($payload[$offset]);
        $offset++;

        if ($length === 0) {
            return '0000-00-00 00:00:00';
        }

        self::requireBytes($payload, $offset, $length);
        $year = (int) self::unpackValue('v', substr($payload, $offset, 2));
        $month = ord($payload[$offset + 2]);
        $day = ord($payload[$offset + 3]);
        $hour = $length >= 7 ? ord($payload[$offset + 4]) : 0;
        $minute = $length >= 7 ? ord($payload[$offset + 5]) : 0;
        $second = $length >= 7 ? ord($payload[$offset + 6]) : 0;
        $microsecond = $length >= 11 ? (int) self::unpackValue('V', substr($payload, $offset + 7, 4)) : 0;
        $offset += $length;

        if ($length === 4) {
            return sprintf('%04d-%02d-%02d', $year, $month, $day);
        }

        $base = sprintf('%04d-%02d-%02d %02d:%02d:%02d', $year, $month, $day, $hour, $minute, $second);

        if ($microsecond > 0) {
            return $base . sprintf('.%06d', $microsecond);
        }

        return $base;
    }

    private static function decodeBinaryTime(string $payload, int &$offset): string
    {
        self::requireBytes($payload, $offset, 1);
        $length = ord($payload[$offset]);
        $offset++;

        if ($length === 0) {
            return '00:00:00';
        }

        self::requireBytes($payload, $offset, $length);
        $negative = ord($payload[$offset]) !== 0;
        $days = (int) self::unpackValue('V', substr($payload, $offset + 1, 4));
        $hours = ord($payload[$offset + 5]);
        $minutes = ord($payload[$offset + 6]);
        $seconds = ord($payload[$offset + 7]);
        $microsecond = $length >= 12 ? (int) self::unpackValue('V', substr($payload, $offset + 8, 4)) : 0;
        $offset += $length;
        $totalHours = $days * 24 + $hours;
        $base = sprintf('%s%02d:%02d:%02d', $negative ? '-' : '', $totalHours, $minutes, $seconds);

        if ($microsecond > 0) {
            return $base . sprintf('.%06d', $microsecond);
        }

        return $base;
    }

    private static function unpackValue(string $format, string $data, int $offset = 0): int|float
    {
        $unpacked = unpack($format, $data, $offset);
        if ($unpacked === false || !isset($unpacked[1])) {
            throw new ProtocolException('Failed to unpack result value');
        }

        return $unpacked[1];
    }

    private static function requireBytes(string $payload, int $offset, int $count): void
    {
        if ($offset + $count > strlen($payload)) {
            throw new ProtocolException('Truncated binary resultset value');
        }
    }
}
