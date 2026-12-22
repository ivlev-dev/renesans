<?php

declare(strict_types=1);

namespace Renesans\Quic\WebTransport\Http2;

use Renesans\Quic\Http3\Http3Exception;

/**
 * Parser and encoder for the WebTransport-Init Structured Field Dictionary
 * (RFC 9651) defined by draft-ietf-webtrans-http2-16 section 4.3.2.
 */
final class WebTransportInit
{
    /** @var list<string> */
    private const array KEYS = ['u', 'bl', 'br'];

    /**
     * @param list<array{0: string, 1: string}> $headers
     * @return array<string, int> Known keys only; unknown keys are ignored.
     */
    public static function fromHeaders(array $headers): array
    {
        $values = [];

        foreach ($headers as $header) {
            if (\strtolower($header[0]) === 'webtransport-init') {
                $values[] = $header[1];
            }
        }

        if ($values === []) {
            return [];
        }

        return self::parse(\implode(', ', $values));
    }

    /**
     * @return array<string, int>
     */
    public static function parse(string $value): array
    {
        $offset = 0;
        $length = \strlen($value);
        $result = [];

        self::skipOws($value, $offset, $length);

        if ($offset >= $length) {
            return [];
        }

        while (true) {
            $key = self::parseKey($value, $offset, $length);
            self::skipOws($value, $offset, $length);
            $parsed = ['type' => 'boolean', 'value' => true];

            if ($offset < $length && $value[$offset] === '=') {
                $offset++;
                self::skipOws($value, $offset, $length);
                $parsed = self::parseBareItem($value, $offset, $length);
                self::skipOws($value, $offset, $length);
            }

            self::parseParameters($value, $offset, $length);

            if (\in_array($key, self::KEYS, true)) {
                if ($parsed['type'] !== 'integer' || !\is_int($parsed['value'])) {
                    throw new Http3Exception('WebTransport-Init key "' . $key . '" must be an Integer');
                }

                if ($parsed['value'] < 0) {
                    throw new Http3Exception('WebTransport-Init key "' . $key . '" must not be negative');
                }

                $result[$key] = $parsed['value'];
            }

            self::skipOws($value, $offset, $length);

            if ($offset >= $length) {
                return $result;
            }

            if ($value[$offset] !== ',') {
                throw new Http3Exception('Malformed WebTransport-Init dictionary');
            }

            $offset++;
            self::skipOws($value, $offset, $length);

            if ($offset >= $length) {
                throw new Http3Exception('Trailing comma in WebTransport-Init dictionary');
            }
        }
    }

    /**
     * @param array<string, int> $limits
     */
    public static function encode(array $limits): string
    {
        $members = [];

        foreach (self::KEYS as $key) {
            if (!\array_key_exists($key, $limits)) {
                continue;
            }

            $value = $limits[$key];

            if ($value < 0) {
                throw new Http3Exception('WebTransport-Init limits must be non-negative integers');
            }

            $members[] = $key . '=' . $value;
        }

        return \implode(', ', $members);
    }

    /**
     * @param array<string, int> $limits
     * @param list<array{0: string, 1: string}> $headers
     * @return list<array{0: string, 1: string}>
     */
    public static function appendHeader(array $headers, array $limits): array
    {
        $encoded = self::encode($limits);

        if ($encoded !== '') {
            $headers[] = ['webtransport-init', $encoded];
        }

        return $headers;
    }

    private static function skipOws(string $value, int &$offset, int $length): void
    {
        while ($offset < $length && ($value[$offset] === ' ' || $value[$offset] === "\t")) {
            $offset++;
        }
    }

    private static function parseKey(string $value, int &$offset, int $length): string
    {
        if ($offset >= $length) {
            throw new Http3Exception('Malformed WebTransport-Init dictionary key');
        }

        $start = $offset;

        if (\preg_match('/^[a-z*][a-z0-9_\-.*]*/', \substr($value, $offset), $match) !== 1) {
            throw new Http3Exception('Malformed WebTransport-Init dictionary key');
        }

        $key = $match[0];
        $offset = $start + \strlen($key);

        return $key;
    }

    /**
     * @return array{type: string, value: mixed}
     */
    private static function parseBareItem(string $value, int &$offset, int $length): array
    {
        if ($offset >= $length) {
            throw new Http3Exception('Missing WebTransport-Init dictionary value');
        }

        $char = $value[$offset];

        if ($char === '-' || ($char >= '0' && $char <= '9')) {
            return self::parseNumber($value, $offset, $length);
        }

        if ($char === '"') {
            return ['type' => 'string', 'value' => self::parseString($value, $offset, $length)];
        }

        if ($char === '?') {
            if ($offset + 1 >= $length || ($value[$offset + 1] !== '0' && $value[$offset + 1] !== '1')) {
                throw new Http3Exception('Malformed WebTransport-Init boolean');
            }

            $boolean = $value[$offset + 1] === '1';
            $offset += 2;

            return ['type' => 'boolean', 'value' => $boolean];
        }

        if ($char === ':') {
            $end = \strpos($value, ':', $offset + 1);

            if ($end === false) {
                throw new Http3Exception('Unterminated WebTransport-Init byte sequence');
            }

            $encoded = \substr($value, $offset + 1, $end - $offset - 1);

            if (\preg_match('/^[A-Za-z0-9+\/]*={0,2}$/', $encoded) !== 1) {
                throw new Http3Exception('Malformed WebTransport-Init byte sequence');
            }

            $offset = $end + 1;

            return ['type' => 'bytes', 'value' => $encoded];
        }

        if (\preg_match('/^[A-Za-z*][!#$%&\'*+\-.^_`|~0-9A-Za-z:\/]*/', \substr($value, $offset), $match) === 1) {
            $token = $match[0];
            $offset += \strlen($token);

            return ['type' => 'token', 'value' => $token];
        }

        throw new Http3Exception('Malformed WebTransport-Init dictionary value');
    }

    /**
     * @return array{type: string, value: int|float}
     */
    private static function parseNumber(string $value, int &$offset, int $length): array
    {
        $start = $offset;

        if ($value[$offset] === '-') {
            $offset++;
        }

        $digitsStart = $offset;

        while ($offset < $length && $value[$offset] >= '0' && $value[$offset] <= '9') {
            $offset++;
        }

        $digitCount = $offset - $digitsStart;

        if ($digitCount === 0) {
            throw new Http3Exception('Malformed WebTransport-Init number');
        }

        if ($offset < $length && $value[$offset] === '.') {
            $offset++;
            $fractionStart = $offset;

            while ($offset < $length && $value[$offset] >= '0' && $value[$offset] <= '9') {
                $offset++;
            }

            if ($offset === $fractionStart) {
                throw new Http3Exception('Malformed WebTransport-Init decimal');
            }

            if ($digitCount > 12 || $offset - $fractionStart > 3) {
                throw new Http3Exception('WebTransport-Init decimal is out of range');
            }

            return ['type' => 'decimal', 'value' => (float) \substr($value, $start, $offset - $start)];
        }

        if ($digitCount > 15) {
            throw new Http3Exception('WebTransport-Init integer is out of range');
        }

        return ['type' => 'integer', 'value' => (int) \substr($value, $start, $offset - $start)];
    }

    private static function parseString(string $value, int &$offset, int $length): string
    {
        $offset++;
        $result = '';

        while ($offset < $length) {
            $char = $value[$offset];

            if ($char === '"') {
                $offset++;

                return $result;
            }

            if ($char === '\\') {
                $offset++;

                if ($offset >= $length || ($value[$offset] !== '"' && $value[$offset] !== '\\')) {
                    throw new Http3Exception('Malformed WebTransport-Init string escape');
                }

                $result .= $value[$offset];
                $offset++;

                continue;
            }

            $code = \ord($char);

            if ($code < 0x20 || $code > 0x7E) {
                throw new Http3Exception('Invalid character in WebTransport-Init string');
            }

            $result .= $char;
            $offset++;
        }

        throw new Http3Exception('Unterminated WebTransport-Init string');
    }

    private static function parseParameters(string $value, int &$offset, int $length): void
    {
        while ($offset < $length && $value[$offset] === ';') {
            $offset++;
            self::skipOws($value, $offset, $length);
            self::parseKey($value, $offset, $length);
            self::skipOws($value, $offset, $length);

            if ($offset < $length && $value[$offset] === '=') {
                $offset++;
                self::skipOws($value, $offset, $length);
                self::parseBareItem($value, $offset, $length);
                self::skipOws($value, $offset, $length);
            }
        }
    }
}
