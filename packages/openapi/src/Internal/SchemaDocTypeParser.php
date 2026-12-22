<?php

declare(strict_types=1);

namespace Renesans\OpenApi\Internal;

use ReflectionClass;
use ReflectionException;
use ReflectionProperty;
use Renesans\Reflection\PropertyMetadata;

/**
 * Parses PHPDoc type annotations used by schema generation.
 *
 * @internal
 */
final class SchemaDocTypeParser
{
    /** @var array<string, string|false> */
    private static array $propertyDocCache = [];

    public function propertyDocType(PropertyMetadata $property): ?string
    {
        $key = $property->declaringClass . "\0" . $property->name;

        if (isset(self::$propertyDocCache[$key])) {
            $cached = self::$propertyDocCache[$key];

            return $cached === false ? null : $cached;
        }

        $docType = $this->resolvePropertyDocType($property);
        self::$propertyDocCache[$key] = $docType ?? false;

        return $docType;
    }

    private function resolvePropertyDocType(PropertyMetadata $property): ?string
    {
        if (!class_exists($property->declaringClass)) {
            return null;
        }

        try {
            $reflection = new ReflectionProperty($property->declaringClass, $property->name);
        } catch (ReflectionException) {
            return null;
        }

        $doc = $reflection->getDocComment();

        if (is_string($doc)) {
            $varType = $this->extractDocType($doc, '@var');

            if ($varType !== null) {
                return $varType;
            }
        }

        if ($property->isPromoted) {
            if (!class_exists($property->declaringClass)) {
                return null;
            }

            try {
                $constructor = (new ReflectionClass($property->declaringClass))->getConstructor();
            } catch (ReflectionException) {
                return null;
            }

            $constructorDoc = $constructor?->getDocComment();

            if (is_string($constructorDoc)) {
                return $this->extractParamDocType($constructorDoc, $property->name);
            }
        }

        return null;
    }

    public function extractDocType(string $doc, string $tag): ?string
    {
        $lines = preg_split('/\R/', $doc);

        if ($lines === false) {
            return null;
        }

        foreach ($lines as $line) {
            $position = strpos($line, $tag);

            if ($position === false) {
                continue;
            }

            $rest = trim(substr($line, $position + strlen($tag)));
            $rest = preg_replace('/\*\/\s*$/', '', $rest) ?? $rest;

            return $this->readTypeToken($rest);
        }

        return null;
    }

    public function extractParamDocType(string $doc, string $parameterName): ?string
    {
        $lines = preg_split('/\R/', $doc);

        if ($lines === false) {
            return null;
        }

        foreach ($lines as $line) {
            $position = strpos($line, '@param');

            if ($position === false) {
                continue;
            }

            $rest = trim(substr($line, $position + 6));
            $rest = preg_replace('/\*\/\s*$/', '', $rest) ?? $rest;

            if (preg_match('/(?<![A-Za-z0-9_])\$' . preg_quote($parameterName, '/') . '(?![A-Za-z0-9_])/', $rest) !== 1) {
                continue;
            }

            return $this->readTypeToken($rest);
        }

        return null;
    }

    public function readTypeToken(string $rest): ?string
    {
        $rest = ltrim($rest);

        if ($rest === '') {
            return null;
        }

        $length = strlen($rest);
        $depth = 0;
        $index = 0;
        $token = '';

        while ($index < $length) {
            $char = $rest[$index];

            if ($char === '<' || $char === '(' || $char === '[' || $char === '{') {
                $depth++;
                $token .= $char;
                $index++;
                continue;
            }

            if ($char === '>' || $char === ')' || $char === ']' || $char === '}') {
                $depth--;
                $token .= $char;
                $index++;
                continue;
            }

            if ($depth === 0 && ($char === ' ' || $char === "\t")) {
                $cursor = $index;

                while ($cursor < $length && ($rest[$cursor] === ' ' || $rest[$cursor] === "\t")) {
                    $cursor++;
                }

                if ($cursor < $length && $rest[$cursor] === '|') {
                    $cursor++;

                    while ($cursor < $length && ($rest[$cursor] === ' ' || $rest[$cursor] === "\t")) {
                        $cursor++;
                    }

                    $tail = $this->readTypeToken(substr($rest, $cursor));

                    if ($tail !== null && !str_starts_with($tail, '$')) {
                        $token = rtrim($token) . '|' . $tail;
                    }

                    break;
                }

                break;
            }

            $token .= $char;
            $index++;
        }

        $token = trim($token);

        if ($token === '' || str_starts_with($token, '$')) {
            return null;
        }

        return $token;
    }

    /**
     * @return list<string>
     */
    public function splitTopLevel(string $expression, string $delimiter): array
    {
        $parts = [];
        $depth = 0;
        $current = '';
        $length = strlen($expression);

        for ($index = 0; $index < $length; $index++) {
            $char = $expression[$index];

            if ($char === '<' || $char === '(' || $char === '[' || $char === '{') {
                $depth++;
            } elseif ($char === '>' || $char === ')' || $char === ']' || $char === '}') {
                $depth--;
            }

            if ($char === $delimiter && $depth === 0) {
                $parts[] = $current;
                $current = '';
                continue;
            }

            $current .= $char;
        }

        $parts[] = $current;

        return $parts;
    }

    public function findTopLevelChar(string $expression, string $needle): ?int
    {
        $depth = 0;
        $length = strlen($expression);

        for ($index = 0; $index < $length; $index++) {
            $char = $expression[$index];

            if ($char === '<' && $depth === 0 && $needle === '<') {
                return $index;
            }

            if ($char === '<' || $char === '(' || $char === '[' || $char === '{') {
                $depth++;
            } elseif ($char === '>' || $char === ')' || $char === ']' || $char === '}') {
                $depth--;
            }
        }

        return null;
    }

    public function isBalancedOuter(string $expression): bool
    {
        $depth = 0;
        $length = strlen($expression);

        for ($index = 0; $index < $length; $index++) {
            $char = $expression[$index];

            if ($char === '(') {
                $depth++;

                if ($depth === 1 && $index > 0) {
                    return false;
                }
            } elseif ($char === ')') {
                $depth--;

                if ($depth === 0 && $index < $length - 1) {
                    return false;
                }
            }
        }

        return $depth === 0;
    }
}
