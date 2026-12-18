<?php

declare(strict_types=1);

namespace Renesans\Database\Postgres\Internal;

final class TypeCodec
{
    public const OID_BOOL = 16;

    public const OID_BYTEA = 17;

    public const OID_INT8 = 20;

    public const OID_INT2 = 21;

    public const OID_INT4 = 23;

    public const OID_JSON = 114;

    public const OID_FLOAT4 = 700;

    public const OID_FLOAT8 = 701;

    public const OID_NUMERIC = 1700;

    public const OID_JSONB = 3802;

    public static function encodeParam(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (\is_bool($value)) {
            return $value ? 't' : 'f';
        }

        if (\is_int($value)) {
            return (string) $value;
        }

        if (\is_float($value)) {
            if (\is_nan($value)) {
                return 'NaN';
            }

            if (\is_infinite($value)) {
                return $value > 0 ? 'Infinity' : '-Infinity';
            }

            return \json_encode($value, \JSON_PRESERVE_ZERO_FRACTION | \JSON_THROW_ON_ERROR);
        }

        if (\is_string($value)) {
            return $value;
        }

        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d H:i:s.uP');
        }

        if (\is_array($value)) {
            return self::encodeArray($value);
        }

        if ($value instanceof \Stringable) {
            return (string) $value;
        }

        throw new \InvalidArgumentException('Unsupported PostgreSQL parameter type: ' . \get_debug_type($value));
    }

    public static function decodeValue(int $oid, ?string $value, int $format = 0): mixed
    {
        if ($value === null) {
            return null;
        }

        return match ($oid) {
            self::OID_BOOL => self::decodeBool($value, $format),
            self::OID_INT2, self::OID_INT4, self::OID_INT8 => self::decodeInt($value, $format),
            self::OID_FLOAT4, self::OID_FLOAT8 => self::decodeFloat($value, $format),
            self::OID_BYTEA => self::decodeBytea($value, $format),
            self::OID_JSON, self::OID_JSONB => self::decodeJson($value, $format, $oid === self::OID_JSONB),
            self::OID_NUMERIC => $value,
            default => $value,
        };
    }

    public static function parseAffectedRows(string $tag): int
    {
        $tag = \trim($tag);

        if ($tag === '') {
            return 0;
        }

        $separator = \strpos($tag, ' ');

        if ($separator === false) {
            return 0;
        }

        $command = \strtoupper(\substr($tag, 0, $separator));
        $rest = \substr($tag, $separator + 1);

        if ($command === 'INSERT') {
            $second = \strpos($rest, ' ');

            if ($second === false) {
                return 0;
            }

            $rest = \substr($rest, $second + 1);
        } elseif (!\in_array($command, ['UPDATE', 'DELETE', 'SELECT', 'MERGE', 'COPY', 'MOVE', 'FETCH'], true)) {
            return 0;
        }

        $tail = \ltrim($rest);

        if ($tail === '' || $tail[0] < '0' || $tail[0] > '9') {
            return 0;
        }

        return (int) $tail;
    }

    /**
     * @param array<mixed> $value
     */
    private static function encodeArray(array $value): string
    {
        $items = [];

        foreach ($value as $item) {
            $items[] = self::encodeArrayElement($item);
        }

        return '{' . \implode(',', $items) . '}';
    }

    private static function encodeArrayElement(mixed $value): string
    {
        if ($value === null) {
            return 'NULL';
        }

        if (\is_array($value)) {
            return self::encodeArray($value);
        }

        if (\is_bool($value)) {
            return $value ? 't' : 'f';
        }

        if (\is_int($value)) {
            return (string) $value;
        }

        if (\is_float($value)) {
            if (\is_nan($value)) {
                return 'NaN';
            }

            if (\is_infinite($value)) {
                return $value > 0 ? 'Infinity' : '-Infinity';
            }

            return \json_encode($value, \JSON_PRESERVE_ZERO_FRACTION | \JSON_THROW_ON_ERROR);
        }

        if ($value instanceof \DateTimeInterface) {
            $string = $value->format('Y-m-d H:i:s.uP');
        } elseif ($value instanceof \Stringable) {
            $string = (string) $value;
        } elseif (\is_string($value)) {
            $string = $value;
        } else {
            throw new \InvalidArgumentException('Unsupported PostgreSQL array element type: ' . \get_debug_type($value));
        }

        if (
            $string === ''
            || \strcasecmp($string, 'NULL') === 0
            || \preg_match('/[{},"\\\\\s]/', $string) === 1
        ) {
            return '"' . \str_replace(['\\', '"'], ['\\\\', '\\"'], $string) . '"';
        }

        return $string;
    }

    private static function decodeBool(string $value, int $format): bool
    {
        if ($format === 1) {
            return $value !== "\x00";
        }

        return $value === 't' || \strtolower($value) === 'true' || $value === '1';
    }

    private static function decodeInt(string $value, int $format): int
    {
        if ($format === 0) {
            return (int) $value;
        }

        $length = \strlen($value);

        if ($length === 2) {
            $unpacked = \unpack('n', $value);
            $result = $unpacked === false ? 0 : $unpacked[1];

            return $result >= 0x8000 ? $result - 0x10000 : $result;
        }

        if ($length === 4) {
            $unpacked = \unpack('N', $value);
            $result = $unpacked === false ? 0 : $unpacked[1];

            return $result >= 0x80000000 ? $result - 0x100000000 : $result;
        }

        if ($length === 8) {
            $unpacked = \unpack('J', $value);
            $result = $unpacked === false ? 0 : $unpacked[1];

            return (int) $result;
        }

        return (int) $value;
    }

    private static function decodeFloat(string $value, int $format): float
    {
        if ($format === 1) {
            $unpacked = \unpack('G', $value);

            return $unpacked === false ? 0.0 : (float) $unpacked[1];
        }

        return match (\strtolower($value)) {
            'nan' => \NAN,
            'infinity', 'inf' => \INF,
            '-infinity', '-inf' => -\INF,
            default => (float) $value,
        };
    }

    private static function decodeBytea(string $value, int $format): string
    {
        if ($format === 1) {
            return $value;
        }

        if (\str_starts_with($value, '\\x')) {
            $decoded = \hex2bin(\substr($value, 2));

            return $decoded === false ? $value : $decoded;
        }

        return self::decodeEscapeBytea($value);
    }

    private static function decodeEscapeBytea(string $value): string
    {
        $result = '';
        $length = \strlen($value);
        $offset = 0;

        while ($offset < $length) {
            $char = $value[$offset];

            if ($char !== '\\') {
                $result .= $char;
                $offset++;
                continue;
            }

            if ($offset + 1 < $length && $value[$offset + 1] === '\\') {
                $result .= '\\';
                $offset += 2;
                continue;
            }

            if ($offset + 3 < $length) {
                $octal = \substr($value, $offset + 1, 3);

                if (\preg_match('/^[0-7]{3}$/', $octal) === 1) {
                    $result .= \chr((int) \octdec($octal) & 0xFF);
                    $offset += 4;
                    continue;
                }
            }

            $result .= $char;
            $offset++;
        }

        return $result;
    }

    private static function decodeJson(string $value, int $format, bool $isJsonb): mixed
    {
        if ($format === 1 && $isJsonb && \str_starts_with($value, "\x01")) {
            $value = \substr($value, 1);
        }

        $decoded = \json_decode($value, true);

        if (\json_last_error() !== \JSON_ERROR_NONE) {
            return $value;
        }

        return $decoded;
    }
}
