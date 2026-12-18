<?php

declare(strict_types=1);

namespace Renesans\Translation;

final class Pluralizer
{
    public static function category(string $locale, int|float $number): string
    {
        $primary = strtolower(substr($locale, 0, strcspn($locale, '_-')));
        $absolute = abs((float) $number);
        $isWhole = floor($absolute) === $absolute;

        if (in_array($primary, ['ja', 'zh', 'ko', 'th', 'vi', 'id', 'ms', 'tr'], true)) {
            return 'other';
        }

        if (in_array($primary, ['ru', 'uk', 'be'], true)) {
            if (!$isWhole) {
                return 'other';
            }
            $n = (int) $absolute;
            $mod10 = $n % 10;
            $mod100 = $n % 100;
            if ($mod10 === 1 && $mod100 !== 11) {
                return 'one';
            }
            if ($mod10 >= 2 && $mod10 <= 4 && !($mod100 >= 12 && $mod100 <= 14)) {
                return 'few';
            }
            if ($mod10 === 0 || $mod10 >= 5 || ($mod100 >= 11 && $mod100 <= 14)) {
                return 'many';
            }

            return 'other';
        }

        if ($primary === 'pl') {
            if (!$isWhole) {
                return 'other';
            }
            $n = (int) $absolute;
            if ($n === 1) {
                return 'one';
            }
            $mod10 = $n % 10;
            $mod100 = $n % 100;
            if ($mod10 >= 2 && $mod10 <= 4 && !($mod100 >= 12 && $mod100 <= 14)) {
                return 'few';
            }

            return 'many';
        }

        if ($primary === 'fr') {
            return $absolute < 2 ? 'one' : 'other';
        }

        return $absolute === 1.0 ? 'one' : 'other';
    }
}
