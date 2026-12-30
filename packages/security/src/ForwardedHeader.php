<?php

declare(strict_types=1);

namespace Renesans\Security;

final class ForwardedHeader
{
    private const string TOKEN_CHARS = "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789!#\$%&'*+-.^_`|~";

    private const string UNQUOTED_VALUE_CHARS = "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789!#\$%&'*+-.^_`|~:[]";

    private const int CACHE_LIMIT = 64;

    /**
     * @var array<string, list<ForwardedElement>>
     */
    private static array $parseCache = [];

    /**
     * @return list<ForwardedElement>
     */
    public static function parse(string $header): array
    {
        if (strlen($header) <= 512 && isset(self::$parseCache[$header])) {
            return self::$parseCache[$header];
        }

        if (preg_match('/[\x00-\x08\x0A-\x1F\x7F]/', $header) === 1) {
            throw new ForwardedHeaderException('Forwarded header contains control characters.');
        }

        $trimmed = trim($header);

        if ($trimmed === '') {
            return [];
        }

        $elements = [];

        foreach (self::splitQuoted($trimmed, ',') as $segment) {
            $segment = trim($segment);

            if ($segment === '') {
                throw new ForwardedHeaderException('Forwarded header contains an empty element.');
            }

            $parameters = [];

            foreach (self::splitQuoted($segment, ';') as $pair) {
                $pair = trim($pair);

                if ($pair === '') {
                    throw new ForwardedHeaderException('Forwarded element contains an empty parameter.');
                }

                $equal = strpos($pair, '=');

                if ($equal === false) {
                    throw new ForwardedHeaderException('Forwarded parameter must contain "=".');
                }

                $name = trim(substr($pair, 0, $equal));
                $rawValue = trim(substr($pair, $equal + 1));

                if ($name === '' || strspn($name, self::TOKEN_CHARS) !== strlen($name)) {
                    throw new ForwardedHeaderException('Invalid Forwarded parameter name.');
                }

                $name = strtolower($name);

                if (array_key_exists($name, $parameters)) {
                    throw new ForwardedHeaderException('Duplicate Forwarded parameter.');
                }

                if ($rawValue === '') {
                    throw new ForwardedHeaderException('Forwarded parameter value must not be empty.');
                }

                $parameters[$name] = self::parseValue($rawValue);
            }

            $elements[] = new ForwardedElement(
                $parameters['for'] ?? null,
                $parameters['by'] ?? null,
                $parameters['proto'] ?? null,
                $parameters['host'] ?? null,
            );
        }

        if (strlen($header) <= 512) {
            if (count(self::$parseCache) >= self::CACHE_LIMIT) {
                unset(self::$parseCache[array_key_first(self::$parseCache)]);
            }

            self::$parseCache[$header] = $elements;
        }

        return $elements;
    }

    /**
     * @return list<ForwardedElement>|null
     */
    public static function tryParse(string $header): ?array
    {
        try {
            return self::parse($header);
        } catch (ForwardedHeaderException) {
            return null;
        }
    }

    private static function parseValue(string $value): string
    {
        if ($value[0] !== '"') {
            if (strspn($value, self::UNQUOTED_VALUE_CHARS) !== strlen($value)) {
                throw new ForwardedHeaderException('Invalid Forwarded parameter value.');
            }

            return $value;
        }

        $length = strlen($value);

        if ($length < 2 || $value[$length - 1] !== '"') {
            throw new ForwardedHeaderException('Unterminated quoted Forwarded parameter value.');
        }

        $inner = substr($value, 1, -1);

        if (strpbrk($inner, "\"\\") === false) {
            return $inner;
        }

        $result = '';
        $index = 1;
        $closed = false;
        $end = $length - 1;

        while ($index <= $end) {
            $char = $value[$index];

            if ($char === '\\') {
                $index++;

                if ($index >= $end) {
                    throw new ForwardedHeaderException('Malformed escape in Forwarded parameter value.');
                }

                $result .= $value[$index];
                $index++;
                continue;
            }

            if ($char === '"') {
                if ($index !== $end) {
                    throw new ForwardedHeaderException('Unexpected data after quoted Forwarded parameter value.');
                }

                $closed = true;
                $index++;
                break;
            }

            $result .= $char;
            $index++;
        }

        if (!$closed) {
            throw new ForwardedHeaderException('Unterminated quoted Forwarded parameter value.');
        }

        return $result;
    }

    /**
     * @return list<string>
     */
    private static function splitQuoted(string $value, string $delimiter): array
    {
        $parts = [];
        $length = strlen($value);
        $quoted = false;
        $escaped = false;
        $start = 0;

        for ($index = 0; $index < $length; $index++) {
            $char = $value[$index];

            if ($quoted) {
                if ($escaped) {
                    $escaped = false;
                } elseif ($char === '\\') {
                    $escaped = true;
                } elseif ($char === '"') {
                    $quoted = false;
                }

                continue;
            }

            if ($char === '"') {
                $quoted = true;
                continue;
            }

            if ($char === $delimiter) {
                $parts[] = substr($value, $start, $index - $start);
                $start = $index + 1;
            }
        }

        if ($quoted || $escaped) {
            throw new ForwardedHeaderException('Unterminated quoted string in Forwarded header.');
        }

        $parts[] = substr($value, $start);

        return $parts;
    }
}
