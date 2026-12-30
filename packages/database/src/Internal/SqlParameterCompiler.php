<?php

declare(strict_types=1);

namespace Renesans\Database\Internal;

use Renesans\Database\Exception\DatabaseException;

final class SqlParameterCompiler
{
    /**
     * @param array<int|string, mixed> $params
     * @return array{sql: string, params: list<mixed>}
     */
    public static function compile(string $sql, array $params, bool $numbered = false, ?string $dialect = null): array
    {
        $dialect = self::normalizeDialect($dialect);

        if ($params === [] && \strpbrk($sql, '?:') === false) {
            return [
                'sql' => $sql,
                'params' => [],
            ];
        }

        $isList = \array_is_list($params);

        if (\strpbrk($sql, "'\"`/:$#-") === false) {
            return self::compileSimplePositional($sql, $params, $numbered);
        }

        if (
            \strpbrk($sql, "'\"`/?$#") === false
            && !\str_contains($sql, '--')
            && \str_contains($sql, ':')
        ) {
            return self::compileNamedSimple($sql, $params, $numbered);
        }

        return self::compileComplex($sql, $params, $numbered, $isList, $dialect);
    }

    /**
     * @param array<int|string, mixed> $params
     * @return array{sql: string, params: list<mixed>}
     */
    private static function compileSimplePositional(string $sql, array $params, bool $numbered): array
    {
        if (!\str_contains($sql, '?')) {
            if ($params !== []) {
                throw new DatabaseException('Extra parameters provided');
            }

            return [
                'sql' => $sql,
                'params' => [],
            ];
        }

        if (!\array_is_list($params)) {
            throw new DatabaseException('Positional parameters must be a list');
        }

        $placeholderCount = \substr_count($sql, '?');
        $paramCount = \count($params);

        if ($placeholderCount > $paramCount) {
            throw new DatabaseException('Missing positional parameter at index ' . $paramCount);
        }

        if ($placeholderCount < $paramCount) {
            throw new DatabaseException('Extra positional parameters provided');
        }

        if (!$numbered) {
            return [
                'sql' => $sql,
                'params' => $params,
            ];
        }

        $output = '';
        $offset = 0;
        $number = 0;

        while (($position = \strpos($sql, '?', $offset)) !== false) {
            $output .= \substr($sql, $offset, $position - $offset) . '$' . (++$number);
            $offset = $position + 1;
        }

        return [
            'sql' => $output . \substr($sql, $offset),
            'params' => $params,
        ];
    }

    /**
     * @param array<int|string, mixed> $params
     * @return array{sql: string, params: list<mixed>}
     */
    private static function compileComplex(
        string $sql,
        array $params,
        bool $numbered,
        bool $isList,
        ?string $dialect,
    ): array {
        $length = \strlen($sql);
        $output = '';
        $compiledParams = [];
        $style = null;
        $usedNamed = [];
        $position = 0;
        $number = 0;
        $index = 0;

        while ($index < $length) {
            $span = \strcspn($sql, "'\"`$#:?/-\\", $index);

            if ($span > 0) {
                $output .= \substr($sql, $index, $span);
                $index += $span;

                if ($index >= $length) {
                    break;
                }
            }

            $char = $sql[$index];

            if ($char === '\\') {
                $output .= $char;
                $index++;
                continue;
            }

            if ($char === "'" || $char === '"' || $char === '`') {
                $allowBackslash = $char === "'" && self::allowsBackslashEscapes($sql, $index, $dialect);
                [$chunk, $index] = self::copyQuoted($sql, $index, $char, $allowBackslash);
                $output .= $chunk;
                continue;
            }

            if ($char === '-' && $index + 1 < $length && $sql[$index + 1] === '-') {
                [$chunk, $index] = self::copyLineComment($sql, $index, $length);
                $output .= $chunk;
                continue;
            }

            if ($char === '#' && $dialect === 'mysql') {
                [$chunk, $index] = self::copyLineComment($sql, $index, $length);
                $output .= $chunk;
                continue;
            }

            if ($char === '/' && $index + 1 < $length && $sql[$index + 1] === '*') {
                [$chunk, $index] = self::copyBlockComment($sql, $index, $length);
                $output .= $chunk;
                continue;
            }

            if ($char === '$' && ($dialect === null || $dialect === 'pgsql')) {
                $dollar = self::copyDollarQuoted($sql, $index, $length);

                if ($dollar !== null) {
                    [$chunk, $index] = $dollar;
                    $output .= $chunk;
                    continue;
                }
            }

            if ($char === ':' && $index + 1 < $length && $sql[$index + 1] === ':') {
                $output .= '::';
                $index += 2;
                continue;
            }

            if ($char === '?') {
                [$output, $index, $style, $position, $number] = self::compilePositional(
                    $sql,
                    $params,
                    $output,
                    $index,
                    $style,
                    $position,
                    $number,
                    $numbered,
                    $isList,
                    $compiledParams,
                );
                continue;
            }

            if ($char === ':') {
                $named = self::parseNamedPlaceholder($sql, $index, $length);

                if ($named === null) {
                    $output .= $char;
                    $index++;
                    continue;
                }

                if ($style === 'positional') {
                    throw new DatabaseException('Cannot mix positional and named parameters');
                }

                $style = 'named';

                if ($isList && $params !== []) {
                    throw new DatabaseException('Named parameters must be an associative array');
                }

                if (!array_key_exists($named['name'], $params)) {
                    throw new DatabaseException('Missing named parameter: :' . $named['name']);
                }

                $usedNamed[$named['name']] = true;
                $compiledParams[] = $params[$named['name']];
                $number++;
                $output .= $numbered ? '$' . $number : '?';
                $index = $named['end'];
                continue;
            }

            $output .= $char;
            $index++;
        }

        self::assertNoExtraParameters($style, $position, $params, $usedNamed);

        return [
            'sql' => $output,
            'params' => $compiledParams,
        ];
    }

    /**
     * @return array{0: string, 1: int}
     */
    private static function copyLineComment(string $sql, int $index, int $length): array
    {
        $end = strpos($sql, "\n", $index);

        if ($end === false) {
            return [substr($sql, $index), $length];
        }

        return [substr($sql, $index, $end - $index + 1), $end + 1];
    }

    /**
     * @return array{0: string, 1: int}
     */
    private static function copyBlockComment(string $sql, int $index, int $length): array
    {
        $end = strpos($sql, '*/', $index + 2);

        if ($end === false) {
            return [substr($sql, $index), $length];
        }

        return [substr($sql, $index, $end - $index + 2), $end + 2];
    }

    /**
     * @return array{0: string, 1: int}|null
     */
    private static function copyDollarQuoted(string $sql, int $index, int $length): ?array
    {
        if (\preg_match('/\G\$([A-Za-z_][A-Za-z0-9_]*)?\$/', $sql, $matches, 0, $index) !== 1) {
            return null;
        }

        $tag = $matches[0];
        $end = strpos($sql, $tag, $index + strlen($tag));

        if ($end === false) {
            return [substr($sql, $index), $length];
        }

        $end += strlen($tag);

        return [substr($sql, $index, $end - $index), $end];
    }

    /**
     * @param array<int|string, mixed> $params
     * @param list<mixed> $compiledParams
     * @return array{0: string, 1: int, 2: ?string, 3: int, 4: int}
     */
    private static function compilePositional(
        string $sql,
        array $params,
        string $output,
        int $index,
        ?string $style,
        int $position,
        int $number,
        bool $numbered,
        bool $isList,
        array &$compiledParams,
    ): array {
        if ($style === 'named') {
            throw new DatabaseException('Cannot mix positional and named parameters');
        }

        $style = 'positional';

        if (!$isList) {
            throw new DatabaseException('Positional parameters must be a list');
        }

        if (!array_key_exists($position, $params)) {
            throw new DatabaseException('Missing positional parameter at index ' . $position);
        }

        $compiledParams[] = $params[$position];
        $position++;
        $number++;
        $output .= $numbered ? '$' . $number : '?';

        return [$output, $index + 1, $style, $position, $number];
    }

    /**
     * @return array{name: string, end: int}|null
     */
    private static function parseNamedPlaceholder(string $sql, int $index, int $length): ?array
    {
        $start = $index + 1;

        if ($start >= $length || !self::isIdentifierStart($sql[$start])) {
            return null;
        }

        $end = $start + 1;

        while ($end < $length && self::isIdentifierPart($sql[$end])) {
            $end++;
        }

        return [
            'name' => substr($sql, $start, $end - $start),
            'end' => $end,
        ];
    }

    /**
     * @param array<int|string, mixed> $params
     * @param array<string, true> $usedNamed
     */
    private static function assertNoExtraParameters(?string $style, int $position, array $params, array $usedNamed): void
    {
        if ($style === null) {
            if ($params !== []) {
                throw new DatabaseException('Extra parameters provided');
            }

            return;
        }

        if ($style === 'positional' && $position !== count($params)) {
            throw new DatabaseException('Extra positional parameters provided');
        }

        if ($style === 'named') {
            foreach ($params as $key => $value) {
                if (!is_string($key) || !isset($usedNamed[$key])) {
                    throw new DatabaseException('Extra named parameter: ' . (string) $key);
                }
            }
        }
    }

    /**
     * @param array<int|string, mixed> $params
     * @return array{sql: string, params: list<mixed>}
     */
    private static function compileNamedSimple(string $sql, array $params, bool $numbered): array
    {
        $isList = \array_is_list($params);
        $length = \strlen($sql);
        $output = '';
        $compiledParams = [];
        $usedNamed = [];
        $index = 0;
        $number = 0;
        $hasNamed = false;

        while (($position = \strpos($sql, ':', $index)) !== false) {
            $output .= \substr($sql, $index, $position - $index);

            if ($position + 1 >= $length) {
                $output .= ':';
                $index = $position + 1;
                continue;
            }

            $next = $sql[$position + 1];

            if ($next === ':') {
                $output .= '::';
                $index = $position + 2;
                continue;
            }

            if (!\ctype_alpha($next) && $next !== '_') {
                $output .= ':';
                $index = $position + 1;
                continue;
            }

            $start = $position + 2;
            $end = $start + \strspn($sql, 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789_', $start);
            $name = \substr($sql, $position + 1, $end - $position - 1);

            if (!$hasNamed) {
                if ($isList && $params !== []) {
                    throw new DatabaseException('Named parameters must be an associative array');
                }

                $hasNamed = true;
            }

            if (!\array_key_exists($name, $params)) {
                throw new DatabaseException('Missing named parameter: :' . $name);
            }

            $usedNamed[$name] = true;
            $compiledParams[] = $params[$name];
            $number++;
            $output .= $numbered ? '$' . $number : '?';
            $index = $end;
        }

        if (!$hasNamed) {
            if ($params !== []) {
                throw new DatabaseException('Extra parameters provided');
            }

            return [
                'sql' => $sql,
                'params' => [],
            ];
        }

        $output .= \substr($sql, $index);

        if (\count($params) !== \count($usedNamed)) {
            foreach ($params as $key => $value) {
                if (!\is_string($key) || !isset($usedNamed[$key])) {
                    throw new DatabaseException('Extra named parameter: ' . (string) $key);
                }
            }
        }

        return [
            'sql' => $output,
            'params' => $compiledParams,
        ];
    }

    /**
     * @return array{0: string, 1: int}
     */
    private static function copyQuoted(string $sql, int $index, string $quote, bool $allowBackslash): array
    {
        $length = strlen($sql);
        $result = $sql[$index];
        $index++;
        $start = $index;

        while ($index < $length) {
            $char = $sql[$index];

            if ($char === '\\' && $allowBackslash && $index + 1 < $length) {
                $index += 2;
                continue;
            }

            if ($char === $quote) {
                if ($index + 1 < $length && $sql[$index + 1] === $quote) {
                    $result .= substr($sql, $start, $index - $start + 2);
                    $index += 2;
                    $start = $index;
                    continue;
                }

                $result .= substr($sql, $start, $index - $start + 1);
                $index++;

                return [$result, $index];
            }

            $index++;
        }

        $result .= substr($sql, $start);

        return [$result, $index];
    }

    private static function normalizeDialect(?string $dialect): ?string
    {
        if ($dialect === null) {
            return null;
        }

        return match (strtolower(trim($dialect))) {
            'postgres', 'postgresql' => 'pgsql',
            'mariadb' => 'mysql',
            'sqlite3' => 'sqlite',
            default => strtolower(trim($dialect)),
        };
    }

    private static function allowsBackslashEscapes(string $sql, int $index, ?string $dialect): bool
    {
        if ($dialect === 'mysql') {
            return true;
        }

        if ($dialect !== 'pgsql') {
            return false;
        }

        if ($index === 0) {
            return false;
        }

        $previous = $sql[$index - 1];

        if ($previous !== 'E' && $previous !== 'e') {
            return false;
        }

        return $index === 1 || !self::isIdentifierPart($sql[$index - 2]);
    }

    private static function isIdentifierStart(string $char): bool
    {
        return ctype_alpha($char) || $char === '_';
    }

    private static function isIdentifierPart(string $char): bool
    {
        return ctype_alnum($char) || $char === '_';
    }
}
