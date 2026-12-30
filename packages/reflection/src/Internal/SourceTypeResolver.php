<?php

declare(strict_types=1);

namespace Renesans\Reflection\Internal;

use ReflectionClass;
use ReflectionFunctionAbstract;
use ReflectionMethod;
use ReflectionProperty;

final class SourceTypeResolver
{
    private const MAX_CACHE_ENTRIES = 64;

    /** @var array<string, list<string>> */
    private static array $lineCache = [];

    /** @var array<string, list<array{int, string, int}|string>> */
    private static array $tokenCache = [];

    /** @var array<string, array{parameters: array<int, string>, parameterNames: array<string, int>, return: ?string}> */
    private static array $methodCache = [];

    /** @var array<string, array<string, string>> */
    private static array $propertyCache = [];

    /**
     * @return array{parameters: array<int, string>, parameterNames: array<string, int>, return: ?string}
     */
    public static function methodSignatureTypes(ReflectionFunctionAbstract $method): array
    {
        $file = $method->getFileName();
        if ($file === false) {
            return ['parameters' => [], 'parameterNames' => [], 'return' => null];
        }

        $start = $method->getStartLine();
        $end = $method->getEndLine();
        if ($start === false || $end === false) {
            return ['parameters' => [], 'parameterNames' => [], 'return' => null];
        }

        clearstatcache(true, $file);
        $mtime = self::quietIntOrFalse(fn (): int|false => filemtime($file));
        $size = self::quietIntOrFalse(fn (): int|false => filesize($file));

        if ($mtime === false || $size === false) {
            return ['parameters' => [], 'parameterNames' => [], 'return' => null];
        }

        $key = $file . '|' . $method->getName() . '|' . $start . '|' . $end . '|' . $mtime . '|' . $size;

        if (isset(self::$methodCache[$key])) {
            return self::$methodCache[$key];
        }

        $lines = self::fileLines($file, $mtime, $size);
        if ($lines === null) {
            return ['parameters' => [], 'parameterNames' => [], 'return' => null];
        }

        $slice = implode('', array_slice($lines, $start - 1, $end - $start + 1));
        $tokens = token_get_all('<?php ' . $slice);
        $count = count($tokens);

        $index = 0;
        while ($index < $count) {
            $token = $tokens[$index];
            if (is_array($token) && $token[0] === T_FUNCTION) {
                break;
            }
            $index++;
        }

        if ($index >= $count) {
            return ['parameters' => [], 'parameterNames' => [], 'return' => null];
        }

        $index++;
        while ($index < $count && $tokens[$index] !== '(') {
            if ($tokens[$index] === '{' || $tokens[$index] === ';') {
                return ['parameters' => [], 'parameterNames' => [], 'return' => null];
            }
            $index++;
        }

        if ($index >= $count) {
            return ['parameters' => [], 'parameterNames' => [], 'return' => null];
        }

        $index++;
        $depth = 1;
        $current = [];
        $rawParameters = [];
        $parameterNames = [];

        for (; $index < $count; $index++) {
            $token = $tokens[$index];
            if ($token === '(') {
                $depth++;
                $current[] = $token;
                continue;
            }
            if ($token === ')') {
                $depth--;
                if ($depth === 0) {
                    if ($current !== []) {
                        $position = count($rawParameters);
                        $rawParameters[] = self::rawType($current, true);
                        $name = self::parameterName($current);
                        if ($name !== null) {
                            $parameterNames[$name] = $position;
                        }
                    }
                    $index++;
                    break;
                }
                $current[] = $token;
                continue;
            }
            if ($token === ',' && $depth === 1) {
                $position = count($rawParameters);
                $rawParameters[] = self::rawType($current, true);
                $name = self::parameterName($current);
                if ($name !== null) {
                    $parameterNames[$name] = $position;
                }
                $current = [];
                continue;
            }
            $current[] = $token;
        }

        $return = null;
        $seenColon = false;
        $returnTokens = [];
        for (; $index < $count; $index++) {
            $token = $tokens[$index];
            if (!$seenColon) {
                if ($token === ':') {
                    $seenColon = true;
                    continue;
                }
                if ($token === '{' || $token === ';') {
                    break;
                }
                continue;
            }
            if ($token === '{' || $token === ';') {
                break;
            }
            $returnTokens[] = $token;
        }

        if ($seenColon) {
            $return = self::rawType($returnTokens);
        }

        $result = ['parameters' => $rawParameters, 'parameterNames' => $parameterNames, 'return' => $return];

        if (count(self::$methodCache) >= self::MAX_CACHE_ENTRIES) {
            array_shift(self::$methodCache);
        }

        self::$methodCache[$key] = $result;

        return $result;
    }

    public static function propertyTypeRaw(ReflectionProperty $property): ?string
    {
        $class = $property->getDeclaringClass();
        $types = self::propertyTypesForClass($class);

        return $types[$property->getName()] ?? null;
    }

    /**
     * @param ReflectionClass<object> $class
     * @return array<string, string>
     */
    private static function propertyTypesForClass(ReflectionClass $class): array
    {
        $file = $class->getFileName();
        if ($file === false) {
            return [];
        }

        $startLine = $class->getStartLine();
        $endLine = $class->getEndLine();
        if ($startLine === false || $endLine === false) {
            return [];
        }

        clearstatcache(true, $file);
        $mtime = self::quietIntOrFalse(fn (): int|false => filemtime($file));
        $size = self::quietIntOrFalse(fn (): int|false => filesize($file));
        if ($mtime === false || $size === false) {
            return [];
        }

        $key = $file . '|' . $class->getName() . '|' . $startLine . '|' . $endLine . '|' . $mtime . '|' . $size;
        if (isset(self::$propertyCache[$key])) {
            return self::$propertyCache[$key];
        }

        $tokens = self::fileTokens($file, $mtime, $size);
        if ($tokens === null) {
            return [];
        }

        $shortName = $class->getShortName();
        $count = count($tokens);
        $braceDepth = 0;
        $parenDepth = 0;
        $found = false;
        $awaitBrace = false;
        $classDepth = null;
        $line = 1;
        $buffer = [];
        $declarationRaw = null;
        $types = [];

        for ($index = 0; $index < $count; $index++) {
            $token = $tokens[$index];
            $id = is_array($token) ? $token[0] : null;
            $text = is_array($token) ? $token[1] : $token;

            if (!$found) {
                if (
                    ($id === T_CLASS || $id === T_TRAIT || $id === T_INTERFACE || $id === T_ENUM)
                    && $line >= $startLine
                    && $line <= $endLine
                ) {
                    $next = $index + 1;
                    while ($next < $count && is_array($tokens[$next]) && in_array($tokens[$next][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                        $next++;
                    }
                    if ($next < $count && is_array($tokens[$next]) && $tokens[$next][0] === T_STRING && $tokens[$next][1] === $shortName) {
                        $found = true;
                        $awaitBrace = true;
                        $index = $next;
                    }
                }
                $line += substr_count($text, "\n");
                continue;
            }

            if ($awaitBrace) {
                if ($token === '{') {
                    $braceDepth++;
                    $classDepth = $braceDepth;
                    $awaitBrace = false;
                    $buffer = [];
                    $declarationRaw = null;
                }
                $line += substr_count($text, "\n");
                continue;
            }

            if ($classDepth === null) {
                $line += substr_count($text, "\n");
                continue;
            }

            if ($token === '{') {
                if ($braceDepth === $classDepth) {
                    $buffer = [];
                    $declarationRaw = null;
                }
                $braceDepth++;
                $line += substr_count($text, "\n");
                continue;
            }

            if ($token === '}') {
                $braceDepth--;
                if ($braceDepth < $classDepth) {
                    break;
                }
                if ($braceDepth === $classDepth) {
                    $buffer = [];
                    $declarationRaw = null;
                }
                $line += substr_count($text, "\n");
                continue;
            }

            if ($braceDepth !== $classDepth) {
                $line += substr_count($text, "\n");
                continue;
            }

            if ($token === '(') {
                $parenDepth++;
            } elseif ($token === ')') {
                $parenDepth = max(0, $parenDepth - 1);
            }

            if ($parenDepth !== 0) {
                $line += substr_count($text, "\n");
                continue;
            }

            if ($token === ';') {
                $buffer = [];
                $declarationRaw = null;
                $line += substr_count($text, "\n");
                continue;
            }

            if ($id === T_VARIABLE) {
                $declarationRaw ??= self::rawType($buffer);
                $types[substr($text, 1)] = $declarationRaw;
                $line += substr_count($text, "\n");
                continue;
            }

            $buffer[] = $token;
            $line += substr_count($text, "\n");
        }

        if (count(self::$propertyCache) >= self::MAX_CACHE_ENTRIES) {
            array_shift(self::$propertyCache);
        }

        self::$propertyCache[$key] = $types;

        return $types;
    }

    /**
     * @param list<array{int, string, int}|string> $tokens
     */
    private static function parameterName(array $tokens): ?string
    {
        foreach ($tokens as $token) {
            if (is_array($token) && $token[0] === T_VARIABLE) {
                return substr($token[1], 1);
            }
        }

        return null;
    }

    /**
     * @return list<string>|null
     */
    private static function fileLines(string $file, int $mtime, int $size): ?array
    {
        $key = $file . '|' . $mtime . '|' . $size;

        if (isset(self::$lineCache[$key])) {
            return self::$lineCache[$key];
        }

        $lines = self::quietMixed(fn (): mixed => file($file));
        if (!is_array($lines)) {
            return null;
        }

        $normalized = [];

        foreach ($lines as $line) {
            if (is_string($line)) {
                $normalized[] = $line;
            }
        }

        if (count(self::$lineCache) >= self::MAX_CACHE_ENTRIES) {
            array_shift(self::$lineCache);
        }

        return self::$lineCache[$key] = $normalized;
    }

    /**
     * @return list<array{int, string, int}|string>|null
     */
    private static function fileTokens(string $file, int $mtime, int $size): ?array
    {
        $key = $file . '|' . $mtime . '|' . $size;

        if (isset(self::$tokenCache[$key])) {
            return self::$tokenCache[$key];
        }

        $code = self::quietStringOrFalse(fn (): string|false => file_get_contents($file));
        if ($code === false) {
            return null;
        }

        $tokens = token_get_all('<?php ' . $code);

        if (count(self::$tokenCache) >= self::MAX_CACHE_ENTRIES) {
            array_shift(self::$tokenCache);
        }

        return self::$tokenCache[$key] = $tokens;
    }

    /**
     * @param list<array{int, string, int}|string> $tokens
     */
    private static function rawType(array $tokens, bool $stopAtVariable = false): string
    {
        $result = '';
        $count = count($tokens);
        for ($index = 0; $index < $count; $index++) {
            $token = $tokens[$index];
            if (is_array($token)) {
                if ($stopAtVariable && $token[0] === T_VARIABLE) {
                    break;
                }

                if ($token[0] === T_ATTRIBUTE) {
                    $depth = 1;
                    $index++;
                    while ($index < $count && $depth > 0) {
                        $inner = $tokens[$index];
                        $innerText = is_array($inner) ? $inner[1] : $inner;
                        if ($innerText === '[') {
                            $depth++;
                        } elseif ($innerText === ']') {
                            $depth--;
                        }
                        $index++;
                    }
                    $index--;
                    continue;
                }

                if (in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                    continue;
                }

                $result = self::appendRawToken($result, $token[1]);
                continue;
            }

            if ($stopAtVariable && $token === '=') {
                break;
            }

            if ($token === '[') {
                $depth = 1;
                $index++;
                while ($index < $count && $depth > 0) {
                    $inner = $tokens[$index];
                    $innerText = is_array($inner) ? $inner[1] : $inner;
                    if ($innerText === '[') {
                        $depth++;
                    } elseif ($innerText === ']') {
                        $depth--;
                    }
                    $index++;
                }
                $index--;
                continue;
            }

            if ($token === '(') {
                $result .= '(';
                continue;
            }

            $result = self::appendRawToken($result, $token);
        }

        return $result;
    }

    private static function appendRawToken(string $result, string $token): string
    {
        if ($result !== '' && $token !== '') {
            $last = $result[\strlen($result) - 1];
            $first = $token[0];

            if (\preg_match('/[A-Za-z0-9_]/', $last) === 1 && \preg_match('/[A-Za-z0-9_]/', $first) === 1) {
                return $result . ' ' . $token;
            }
        }

        return $result . $token;
    }

    private static function quietIntOrFalse(callable $operation): int|false
    {
        set_error_handler(static function (): bool {
            return true;
        });

        try {
            $result = $operation();

            return is_int($result) ? $result : false;
        } finally {
            restore_error_handler();
        }
    }

    private static function quietMixed(callable $operation): mixed
    {
        set_error_handler(static function (): bool {
            return true;
        });

        try {
            return $operation();
        } finally {
            restore_error_handler();
        }
    }

    private static function quietStringOrFalse(callable $operation): string|false
    {
        set_error_handler(static function (): bool {
            return true;
        });

        try {
            $result = $operation();

            return is_string($result) ? $result : false;
        } finally {
            restore_error_handler();
        }
    }
}
