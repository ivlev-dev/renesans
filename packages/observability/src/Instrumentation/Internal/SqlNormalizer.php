<?php

declare(strict_types=1);

namespace Renesans\Observability\Instrumentation\Internal;

final class SqlNormalizer
{
    private const int MAX_STATEMENT_LENGTH = 256;

    public static function operation(string $sql): string
    {
        $withoutComments = preg_replace('/^\s*(?:(?:--[^\n]*(?:\n|$))|\/\*.*?\*\/\s*)*/s', '', $sql) ?? $sql;

        if (preg_match('/^[\s(]*([A-Za-z]+)/', $withoutComments, $matches) !== 1) {
            return 'UNKNOWN';
        }

        $operation = preg_replace('/[^A-Z0-9_]/', '', strtoupper($matches[1])) ?? '';

        if ($operation === '') {
            return 'UNKNOWN';
        }

        return substr($operation, 0, 32);
    }

    public static function normalize(string $sql): ?string
    {
        $trimmed = trim($sql);

        if ($trimmed === '') {
            return null;
        }

        $length = strlen($trimmed);
        $result = '';
        $inSingleQuote = false;
        $inDoubleQuote = false;
        $inLineComment = false;
        $inBlockComment = false;

        for ($index = 0; $index < $length; $index++) {
            $char = $trimmed[$index];
            $next = $index + 1 < $length ? $trimmed[$index + 1] : '';

            if ($inLineComment) {
                if ($char === "\n") {
                    $inLineComment = false;
                    self::appendSpace($result);
                }

                continue;
            }

            if ($inBlockComment) {
                if ($char === '*' && $next === '/') {
                    $inBlockComment = false;
                    $index++;
                    self::appendSpace($result);
                }

                continue;
            }

            if ($inSingleQuote) {
                if ($char === '\\') {
                    $index++;
                    continue;
                }

                if ($char === "'") {
                    if ($next === "'") {
                        $index++;
                        continue;
                    }

                    $inSingleQuote = false;
                }

                continue;
            }

            if ($inDoubleQuote) {
                $result .= $char;

                if ($char === '"') {
                    if ($next === '"') {
                        $result .= $next;
                        $index++;
                        continue;
                    }

                    $inDoubleQuote = false;
                }

                continue;
            }

            if ($char === '-' && $next === '-') {
                $inLineComment = true;
                $index++;

                continue;
            }

            if ($char === '/' && $next === '*') {
                $inBlockComment = true;
                $index++;

                continue;
            }

            if ($char === "'") {
                $inSingleQuote = true;
                $result .= '?';

                continue;
            }

            if ($char === '"') {
                $inDoubleQuote = true;
                $result .= $char;

                continue;
            }

            if (ctype_space($char)) {
                self::appendSpace($result);

                continue;
            }

            if (ctype_digit($char)) {
                $previous = $index > 0 ? $trimmed[$index - 1] : '';

                if ($previous === '' || preg_match('/[A-Za-z0-9_$]/', $previous) !== 1) {
                    $result .= '?';

                    while ($index + 1 < $length && preg_match('/[0-9.]/', $trimmed[$index + 1]) === 1) {
                        $index++;
                    }

                    continue;
                }
            }

            $result .= $char;
        }

        $normalized = trim($result);

        if ($normalized === '') {
            return null;
        }

        if (strlen($normalized) > self::MAX_STATEMENT_LENGTH) {
            return substr($normalized, 0, self::MAX_STATEMENT_LENGTH - 3) . '...';
        }

        return $normalized;
    }

    private static function appendSpace(string &$result): void
    {
        if ($result === '' || str_ends_with($result, ' ')) {
            return;
        }

        $result .= ' ';
    }
}
