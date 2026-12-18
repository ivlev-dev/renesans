<?php

declare(strict_types=1);

namespace Renesans\Database\Mysql\Internal;

use DateTimeInterface;
use InvalidArgumentException;
use Stringable;

final class ValueEncoder
{
    private function __construct()
    {
    }

    /**
     * @param list<mixed> $params
     * @return array{nullBitmap: string, types: string, values: string}
     */
    public static function encodeParams(array $params): array
    {
        $count = count($params);
        $nullBitmap = str_repeat("\x00", intdiv($count + 7, 8));
        $types = '';
        $values = '';

        foreach ($params as $index => $value) {
            if ($value === null) {
                $byteIndex = intdiv($index, 8);
                $bitIndex = $index % 8;
                $nullBitmap[$byteIndex] = chr((ord($nullBitmap[$byteIndex]) | (1 << $bitIndex)) & 0xFF);
                $types .= pack('v', Protocol::TYPE_VAR_STRING);
                continue;
            }

            if (is_bool($value)) {
                $types .= pack('v', Protocol::TYPE_TINY);
                $values .= chr($value ? 1 : 0);
                continue;
            }

            if (is_int($value)) {
                $types .= pack('v', Protocol::TYPE_LONGLONG);
                $values .= pack('P', $value);
                continue;
            }

            if (is_float($value)) {
                $types .= pack('v', Protocol::TYPE_DOUBLE);
                $values .= pack('e', $value);
                continue;
            }

            if ($value instanceof DateTimeInterface) {
                $string = $value->format('Y-m-d H:i:s');
                $types .= pack('v', Protocol::TYPE_VAR_STRING);
                $values .= PacketCodec::encodeLenencString($string);
                continue;
            }

            if (is_string($value)) {
                $types .= pack('v', Protocol::TYPE_VAR_STRING);
                $values .= PacketCodec::encodeLenencString($value);
                continue;
            }

            if ($value instanceof Stringable) {
                $string = (string) $value;
                $types .= pack('v', Protocol::TYPE_VAR_STRING);
                $values .= PacketCodec::encodeLenencString($string);
                continue;
            }

            throw new InvalidArgumentException('Unsupported MySQL parameter type: ' . get_debug_type($value));
        }

        return [
            'nullBitmap' => $nullBitmap,
            'types' => $types,
            'values' => $values,
        ];
    }
}
