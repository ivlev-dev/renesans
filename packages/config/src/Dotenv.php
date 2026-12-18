<?php

declare(strict_types=1);

namespace Renesans\Config;

use Renesans\Config\Exception\ConfigException;

final class Dotenv
{
    private const ESCAPED_DOLLAR = "\0__CONFIG_ESCAPED_DOLLAR__\0";

    /**
     * @return array<string, string>
     */
    public static function parse(string $contents): array
    {
        $result = [];
        $normalized = str_contains($contents, "\r")
            ? str_replace(["\r\n", "\r"], "\n", $contents)
            : $contents;
        $lines = explode("\n", $normalized);

        foreach ($lines as $lineNumber => $line) {
            $trimmed = trim($line);

            if ($trimmed === '' || $trimmed[0] === '#') {
                continue;
            }

            if (str_starts_with($trimmed, 'export')) {
                $afterExport = substr($trimmed, 6);

                if ($afterExport !== '' && ctype_space($afterExport[0])) {
                    $trimmed = ltrim($afterExport);
                }
            }

            $equalsPosition = strpos($trimmed, '=');

            if ($equalsPosition === false) {
                throw new ConfigException(sprintf('Invalid dotenv line %d: missing "="', $lineNumber + 1));
            }

            $key = trim(substr($trimmed, 0, $equalsPosition));
            $keyLength = strlen($key);

            if (
                $keyLength === 0
                || ($key[0] !== '_' && !ctype_alpha($key[0]))
                || strspn($key, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_') !== $keyLength
            ) {
                throw new ConfigException(sprintf('Invalid dotenv key "%s" on line %d', $key, $lineNumber + 1));
            }

            $rawValue = ltrim(substr($trimmed, $equalsPosition + 1));

            if ($rawValue === '') {
                $result[$key] = '';
                continue;
            }

            $first = $rawValue[0];

            if ($first === '"') {
                $result[$key] = self::parseDoubleQuoted($rawValue, $result, $lineNumber + 1);
                continue;
            }

            if ($first === "'") {
                $result[$key] = self::parseSingleQuoted($rawValue, $result, $lineNumber + 1);
                continue;
            }

            if (!str_contains($rawValue, '#') && !str_contains($rawValue, '$')) {
                $result[$key] = rtrim($rawValue, " \t");
                continue;
            }

            $result[$key] = self::parseUnquoted($rawValue, $result);
        }

        return $result;
    }

    /**
     * @return array<string, string>
     */
    public static function parseFile(string $path): array
    {
        if (!is_file($path)) {
            throw new ConfigException(sprintf('Dotenv file not found: %s', $path));
        }

        $contents = file_get_contents($path);

        if ($contents === false) {
            throw new ConfigException(sprintf('Unable to read dotenv file: %s', $path));
        }

        return self::parse($contents);
    }

    /**
     * @param array<string, string> $parsed
     */
    private static function parseDoubleQuoted(string $rawValue, array $parsed, int $lineNumber): string
    {
        $length = strlen($rawValue);
        $buffer = '';
        $closed = false;
        $i = 1;

        while ($i < $length) {
            $span = strcspn($rawValue, "\\\"", $i);

            if ($span > 0) {
                $buffer .= substr($rawValue, $i, $span);
                $i += $span;
            }

            if ($i >= $length) {
                break;
            }

            if ($rawValue[$i] === '\\') {
                if ($i + 1 >= $length) {
                    $buffer .= '\\';
                    break;
                }

                $next = $rawValue[++$i];
                $buffer .= match ($next) {
                    'n' => "\n",
                    'r' => "\r",
                    't' => "\t",
                    '"' => '"',
                    '\\' => '\\',
                    '$' => self::ESCAPED_DOLLAR,
                    default => '\\' . $next,
                };
                $i++;
                continue;
            }

            $closed = true;
            self::assertTrailingComment(substr($rawValue, $i + 1), $lineNumber);
            break;
        }

        if (!$closed) {
            throw new ConfigException(sprintf('Unterminated double-quoted value on line %d', $lineNumber));
        }

        return self::interpolate($buffer, $parsed);
    }

    /**
     * @param array<string, string> $parsed
     */
    private static function parseSingleQuoted(string $rawValue, array $parsed, int $lineNumber): string
    {
        $end = strpos($rawValue, "'", 1);

        if ($end === false) {
            throw new ConfigException(sprintf('Unterminated single-quoted value on line %d', $lineNumber));
        }

        self::assertTrailingComment(substr($rawValue, $end + 1), $lineNumber);

        return substr($rawValue, 1, $end - 1);
    }

    /**
     * @param array<string, string> $parsed
     */
    private static function parseUnquoted(string $rawValue, array $parsed): string
    {
        if (str_starts_with($rawValue, '#')) {
            return '';
        }

        $commentPosition = null;

        if (str_contains($rawValue, '#') && preg_match('/\s#/', $rawValue, $matches, PREG_OFFSET_CAPTURE) === 1) {
            $commentPosition = $matches[0][1];
        }

        $value = $commentPosition === null ? $rawValue : substr($rawValue, 0, $commentPosition);
        $value = rtrim($value, " \t");

        return self::interpolate($value, $parsed);
    }

    private static function assertTrailingComment(string $remainder, int $lineNumber): void
    {
        $trimmed = trim($remainder);

        if ($trimmed === '' || str_starts_with($trimmed, '#')) {
            return;
        }

        throw new ConfigException(sprintf('Unexpected content after quoted value on line %d', $lineNumber));
    }

    /**
     * @param array<string, string> $parsed
     */
    private static function interpolate(string $value, array $parsed): string
    {
        if (!str_contains($value, '$')) {
            return str_contains($value, "\0")
                ? str_replace(self::ESCAPED_DOLLAR, '$', $value)
                : $value;
        }

        $result = '';
        $offset = 0;
        $length = strlen($value);
        $nameChars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_';

        while (($position = strpos($value, '$', $offset)) !== false) {
            if ($position > $offset) {
                $result .= substr($value, $offset, $position - $offset);
            }

            $next = $position + 1 < $length ? $value[$position + 1] : '';
            $name = '';
            $end = $position + 1;

            if ($next === '{') {
                $close = strpos($value, '}', $position + 2);

                if ($close !== false) {
                    $candidate = substr($value, $position + 2, $close - $position - 2);
                    $candidateLength = strlen($candidate);

                    if (
                        $candidateLength > 0
                        && ($candidate[0] === '_' || ctype_alpha($candidate[0]))
                        && strspn($candidate, $nameChars) === $candidateLength
                    ) {
                        $name = $candidate;
                        $end = $close + 1;
                    }
                }
            } elseif ($next !== '' && ($next === '_' || ctype_alpha($next))) {
                $span = strspn($value, $nameChars, $position + 1);
                $name = substr($value, $position + 1, $span);
                $end = $position + 1 + $span;
            }

            if ($name !== '' && array_key_exists($name, $parsed)) {
                $result .= $parsed[$name];
            } else {
                $result .= substr($value, $position, $end - $position);
            }

            $offset = $end;
        }

        if ($offset < $length) {
            $result .= substr($value, $offset);
        }

        return str_contains($result, "\0")
            ? str_replace(self::ESCAPED_DOLLAR, '$', $result)
            : $result;
    }
}
