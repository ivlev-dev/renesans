<?php

declare(strict_types=1);

namespace Renesans\Translation;

final class ChoiceSelector
{
    /**
     * @var array<string, array{type: 'explicit', rules: list<array{0: float, 1: float, 2: string}>, fallback: string}|array{type: 'categories', categories: array<string, string>, fallback: string}|array{type: 'plain'}>
     */
    private static array $compiled = [];

    public static function select(string $template, int|float $number, string $locale): string
    {
        if (isset(self::$compiled[$template])) {
            $compiled = self::$compiled[$template];
        } else {
            if (count(self::$compiled) >= 2048) {
                self::$compiled = [];
            }

            $compiled = self::compile($template);
            self::$compiled[$template] = $compiled;
        }

        if ($compiled['type'] === 'explicit') {
            foreach ($compiled['rules'] as [$min, $max, $message]) {
                if ($number >= $min && $number <= $max) {
                    return $message;
                }
            }

            return $compiled['fallback'];
        }

        if ($compiled['type'] === 'categories') {
            $category = Pluralizer::category($locale, $number);
            if (array_key_exists($category, $compiled['categories'])) {
                return $compiled['categories'][$category];
            }
            if (array_key_exists('other', $compiled['categories'])) {
                return $compiled['categories']['other'];
            }

            return $compiled['fallback'];
        }

        return $template;
    }

    /**
     * @return array{type: 'explicit', rules: list<array{0: float, 1: float, 2: string}>, fallback: string}|array{type: 'categories', categories: array<string, string>, fallback: string}|array{type: 'plain'}
     */
    private static function compile(string $template): array
    {
        $segments = self::split($template);

        $explicit = self::parseExplicit($segments);
        if ($explicit !== null) {
            return [
                'type' => 'explicit',
                'rules' => $explicit,
                'fallback' => $explicit[count($explicit) - 1][2],
            ];
        }

        $categories = self::parseCategories($segments);
        if ($categories !== null) {
            $last = end($categories);

            return [
                'type' => 'categories',
                'categories' => $categories,
                'fallback' => $last === false ? $template : $last,
            ];
        }

        return ['type' => 'plain'];
    }

    /**
     * @return list<string>
     */
    private static function split(string $template): array
    {
        $segments = [];
        $current = '';
        $depthBrace = 0;
        $depthBracket = 0;
        $length = strlen($template);
        for ($i = 0; $i < $length; $i++) {
            $char = $template[$i];
            if ($char === '{') {
                $depthBrace++;
            } elseif ($char === '}' && $depthBrace > 0) {
                $depthBrace--;
            } elseif ($char === '[') {
                $depthBracket++;
            } elseif ($char === ']' && $depthBracket > 0) {
                $depthBracket--;
            }

            if ($char === '|' && $depthBrace === 0 && $depthBracket === 0) {
                $segments[] = $current;
                $current = '';
                continue;
            }
            $current .= $char;
        }
        $segments[] = $current;

        return $segments;
    }

    /**
     * @param list<string> $segments
     * @return list<array{0: float, 1: float, 2: string}>|null
     */
    private static function parseExplicit(array $segments): ?array
    {
        $rules = [];
        foreach ($segments as $segment) {
            if (preg_match('/\A\s*(?:\{([^{}]+)\}|\[([^\[\]]+)\])\s*(.*)\z/s', $segment, $matches) !== 1) {
                return null;
            }
            $braced = $matches[1];
            $content = trim($braced !== '' ? $braced : $matches[2]);
            $message = $matches[3];
            if (preg_match('/\A(-?\d+(?:\.\d+)?|\*)(?:\s*,\s*(-?\d+(?:\.\d+)?|\*))?\z/', $content, $bounds) !== 1) {
                return null;
            }
            $hasComma = str_contains($content, ',');
            if (!$hasComma) {
                if ($bounds[1] === '*') {
                    return null;
                }
                $value = (float) $bounds[1];
                $rules[] = [$value, $value, $message];
                continue;
            }
            $lower = $bounds[1] === '*' ? -INF : (float) $bounds[1];
            $upper = ($bounds[2] ?? '') === '*' ? INF : (float) ($bounds[2] ?? '');
            if ($lower > $upper) {
                return null;
            }
            $rules[] = [$lower, $upper, $message];
        }

        return $rules;
    }

    /**
     * @param list<string> $segments
     * @return array<string, string>|null
     */
    private static function parseCategories(array $segments): ?array
    {
        $categories = [];
        foreach ($segments as $segment) {
            if (preg_match('/\A\s*(zero|one|two|few|many|other)\s*:\s*(.*)\z/s', $segment, $matches) !== 1) {
                return null;
            }
            $categories[$matches[1]] = $matches[2];
        }

        return $categories;
    }
}
