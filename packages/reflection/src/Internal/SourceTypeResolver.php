<?php

declare(strict_types=1);

namespace Renesans\Reflection\Internal;

use ReflectionFunctionAbstract;
use ReflectionMethod;
use ReflectionProperty;

final class SourceTypeResolver
{
    /**
     * @return array{parameters: array<int, string>, return: ?string}
     */
    public static function methodSignatureTypes(ReflectionFunctionAbstract $method): array
    {
        $file = $method->getFileName();
        if ($file === false) {
            return ['parameters' => [], 'return' => null];
        }

        // Best-effort filesystem access: path/permission race is expected; result checked by caller.
        $lines = @file($file);
        if ($lines === false) {
            return ['parameters' => [], 'return' => null];
        }

        $start = $method->getStartLine();
        $end = $method->getEndLine();
        if ($start === false || $end === false) {
            return ['parameters' => [], 'return' => null];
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
            return ['parameters' => [], 'return' => null];
        }

        $index++;
        while ($index < $count && $tokens[$index] !== '(') {
            if ($tokens[$index] === '{' || $tokens[$index] === ';') {
                return ['parameters' => [], 'return' => null];
            }
            $index++;
        }

        if ($index >= $count) {
            return ['parameters' => [], 'return' => null];
        }

        $index++;
        $depth = 1;
        $current = [];
        $rawParameters = [];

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
                        $rawParameters[] = self::rawType($current);
                    }
                    $index++;
                    break;
                }
                $current[] = $token;
                continue;
            }
            if ($token === ',' && $depth === 1) {
                $rawParameters[] = self::rawType($current);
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
            $text = is_array($token) ? $token[1] : $token;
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

        return ['parameters' => $rawParameters, 'return' => $return];
    }

    public static function propertyTypeRaw(ReflectionProperty $property): ?string
    {
        $class = $property->getDeclaringClass();
        $file = $class->getFileName();
        if ($file === false) {
            return null;
        }

        // Best-effort filesystem access: path/permission race is expected; result checked by caller.
        $code = @file_get_contents($file);
        if ($code === false) {
            return null;
        }

        $tokens = token_get_all('<?php ' . $code);
        $count = count($tokens);
        $shortName = $class->getShortName();
        $target = '$' . $property->getName();

        $braceDepth = 0;
        $parenDepth = 0;
        $found = false;
        $awaitBrace = false;
        $classDepth = null;
        $buffer = [];

        for ($index = 0; $index < $count; $index++) {
            $token = $tokens[$index];
            $id = is_array($token) ? $token[0] : null;
            $text = is_array($token) ? $token[1] : $token;

            if (!$found) {
                if ($id === T_CLASS || $id === T_TRAIT || $id === T_INTERFACE || $id === T_ENUM) {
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
                continue;
            }

            if ($awaitBrace) {
                if ($token === '{') {
                    $braceDepth++;
                    $classDepth = $braceDepth;
                    $awaitBrace = false;
                    $buffer = [];
                }
                continue;
            }

            if ($classDepth === null) {
                continue;
            }

            if ($token === '{') {
                if ($braceDepth === $classDepth) {
                    $buffer = [];
                }
                $braceDepth++;
                continue;
            }

            if ($token === '}') {
                $braceDepth--;
                if ($braceDepth < $classDepth) {
                    return null;
                }
                if ($braceDepth === $classDepth) {
                    $buffer = [];
                }
                continue;
            }

            if ($braceDepth !== $classDepth) {
                continue;
            }

            if ($token === '(') {
                $parenDepth++;
            } elseif ($token === ')') {
                $parenDepth = max(0, $parenDepth - 1);
            }

            if ($parenDepth !== 0) {
                continue;
            }

            if ($token === ';') {
                $buffer = [];
                continue;
            }

            if ($id === T_VARIABLE && $text === $target) {
                return self::rawType($buffer);
            }

            $buffer[] = $token;
        }

        return null;
    }

    /**
     * @param list<array{int, string, int}|string> $tokens
     */
    private static function rawType(array $tokens): string
    {
        $result = '';
        $count = count($tokens);
        for ($index = 0; $index < $count; $index++) {
            $token = $tokens[$index];
            if (is_array($token)) {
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

                $result .= $token[1];
                continue;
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

            $result .= $token;
        }

        return $result;
    }
}
