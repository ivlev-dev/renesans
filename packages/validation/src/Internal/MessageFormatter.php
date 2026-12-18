<?php

declare(strict_types=1);

namespace Renesans\Validation\Internal;

use Stringable;

final class MessageFormatter
{
    /**
     * @param array<string, mixed> $replacements
     */
    public static function format(string $template, array $replacements): string
    {
        $search = [];
        $replace = [];
        foreach ($replacements as $name => $value) {
            $search[] = '{{' . $name . '}}';
            $replace[] = self::stringify($value);
        }

        return str_replace($search, $replace, $template);
    }

    public static function stringify(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_string($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        if ($value instanceof Stringable) {
            return (string) $value;
        }

        if (is_array($value)) {
            $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            return $encoded === false ? 'Array' : $encoded;
        }

        if (is_object($value)) {
            return $value::class;
        }

        return get_debug_type($value);
    }

    /**
     * @param array<int|string, mixed> $choices
     */
    public static function choices(array $choices): string
    {
        $parts = [];
        foreach ($choices as $choice) {
            $parts[] = self::stringify($choice);
        }

        return implode(', ', $parts);
    }
}
