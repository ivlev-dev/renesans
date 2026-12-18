<?php

declare(strict_types=1);

namespace Renesans\Redis\Internal;

final class RespDecoder
{
    /**
     * @param-out int $end
     */
    public static function decode(string $data, int $offset = 0, ?int &$end = null): mixed
    {
        $length = strlen($data);
        $position = $offset;
        $value = self::parseValue($data, $position, $length);
        $end = $position;

        return $value;
    }

    private static function parseValue(string $data, int &$position, int $length): mixed
    {
        if ($position >= $length) {
            throw new IncompleteFrameException('Incomplete RESP frame');
        }

        $prefix = $data[$position];
        $position++;

        return match ($prefix) {
            '+' => self::readLine($data, $position, $length),
            '-' => self::parseError(self::readLine($data, $position, $length)),
            ':' => self::parseInteger(self::readLine($data, $position, $length)),
            '$' => self::parseBulkString($data, $position, $length),
            '*' => self::parseArray($data, $position, $length),
            '_' => self::parseNull($data, $position, $length),
            '#' => self::parseBoolean(self::readLine($data, $position, $length)),
            ',' => self::parseDouble(self::readLine($data, $position, $length)),
            '%' => self::parseMap($data, $position, $length),
            '~' => self::parseSet($data, $position, $length),
            '(' => self::parseBigNumber(self::readLine($data, $position, $length)),
            '=' => self::parseVerbatim($data, $position, $length),
            '>' => self::parsePush($data, $position, $length),
            '|' => self::parseAttribute($data, $position, $length),
            default => throw new ProtocolException(sprintf('Unknown RESP type prefix: %s', $prefix)),
        };
    }

    private static function readLine(string $data, int &$position, int $length): string
    {
        $end = strpos($data, "\r\n", $position);

        if ($end === false) {
            throw new IncompleteFrameException('Incomplete RESP line');
        }

        $line = substr($data, $position, $end - $position);
        $position = $end + 2;

        return $line;
    }

    private static function readBytes(string $data, int &$position, int $length, int $size): string
    {
        if ($size < 0) {
            throw new ProtocolException('Negative RESP byte length');
        }

        if ($position + $size + 2 > $length) {
            throw new IncompleteFrameException('Incomplete RESP payload');
        }

        $payload = substr($data, $position, $size);

        if ($data[$position + $size] !== "\r" || $data[$position + $size + 1] !== "\n") {
            throw new ProtocolException('RESP payload must be terminated by CRLF');
        }

        $position += $size + 2;

        return $payload;
    }

    private static function parseInteger(string $line): int
    {
        $length = strlen($line);

        if ($length === 0) {
            throw new ProtocolException('Invalid RESP integer: ' . $line);
        }

        $index = 0;
        $negative = false;

        if ($line[0] === '-') {
            $negative = true;
            $index = 1;

            if ($length === 1) {
                throw new ProtocolException('Invalid RESP integer: ' . $line);
            }
        }

        if ($length > 18) {
            for ($position = $index; $position < $length; $position++) {
                $code = ord($line[$position]) - 48;

                if ($code < 0 || $code > 9) {
                    throw new ProtocolException('Invalid RESP integer: ' . $line);
                }
            }

            return (int) $line;
        }

        $value = 0;

        for (; $index < $length; $index++) {
            $code = ord($line[$index]) - 48;

            if ($code < 0 || $code > 9) {
                throw new ProtocolException('Invalid RESP integer: ' . $line);
            }

            $value = $value * 10 + $code;
        }

        return $negative ? -$value : $value;
    }

    private static function parseError(string $line): RespError
    {
        $space = strpos($line, ' ');

        if ($space === false) {
            return new RespError($line, '');
        }

        return new RespError(substr($line, 0, $space), substr($line, $space + 1));
    }

    private static function parseBulkString(string $data, int &$position, int $length): ?string
    {
        $size = self::parseInteger(self::readLine($data, $position, $length));

        if ($size < 0) {
            return null;
        }

        return self::readBytes($data, $position, $length, $size);
    }

    /**
     * @return list<mixed>|null
     */
    private static function parseArray(string $data, int &$position, int $length): ?array
    {
        $count = self::parseInteger(self::readLine($data, $position, $length));

        if ($count < 0) {
            return null;
        }

        $items = [];

        for ($index = 0; $index < $count; $index++) {
            $items[] = self::parseValue($data, $position, $length);
        }

        return $items;
    }

    private static function parseNull(string $data, int &$position, int $length): null
    {
        self::readLine($data, $position, $length);

        return null;
    }

    private static function parseBoolean(string $line): bool
    {
        return match ($line) {
            't' => true,
            'f' => false,
            default => throw new ProtocolException('Invalid RESP boolean: ' . $line),
        };
    }

    private static function parseDouble(string $line): float
    {
        if (is_numeric($line)) {
            return (float) $line;
        }

        return match (strtolower($line)) {
            'inf', '+inf' => INF,
            '-inf' => -INF,
            'nan' => NAN,
            default => throw new ProtocolException('Invalid RESP double: ' . $line),
        };
    }

    /**
     * @return array<int|string, mixed>|null
     */
    private static function parseMap(string $data, int &$position, int $length): ?array
    {
        $count = self::parseInteger(self::readLine($data, $position, $length));

        if ($count < 0) {
            return null;
        }

        $map = [];

        for ($index = 0; $index < $count; $index++) {
            $key = self::parseValue($data, $position, $length);
            $value = self::parseValue($data, $position, $length);

            if (!is_int($key) && !is_string($key)) {
                throw new ProtocolException('RESP map keys must be integers or strings');
            }

            $map[$key] = $value;
        }

        return $map;
    }

    /**
     * @return list<mixed>|null
     */
    private static function parseSet(string $data, int &$position, int $length): ?array
    {
        return self::parseArray($data, $position, $length);
    }

    private static function parseBigNumber(string $line): string
    {
        if (preg_match('/^-?\d+$/', $line) !== 1) {
            throw new ProtocolException('Invalid RESP big number: ' . $line);
        }

        return $line;
    }

    private static function parseVerbatim(string $data, int &$position, int $length): string
    {
        $size = self::parseInteger(self::readLine($data, $position, $length));

        if ($size < 0) {
            throw new ProtocolException('Invalid RESP verbatim length');
        }

        $payload = self::readBytes($data, $position, $length, $size);

        if (strlen($payload) >= 4 && $payload[3] === ':') {
            return substr($payload, 4);
        }

        return $payload;
    }

    private static function parsePush(string $data, int &$position, int $length): RespPush
    {
        $items = self::parseArray($data, $position, $length);

        return new RespPush($items ?? []);
    }

    private static function parseAttribute(string $data, int &$position, int $length): mixed
    {
        self::parseMap($data, $position, $length);

        return self::parseValue($data, $position, $length);
    }
}
