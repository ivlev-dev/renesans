<?php

declare(strict_types=1);

namespace Renesans\Validation\Internal;

final class Path
{
    /**
     * @return list<string>
     */
    public static function segments(string $path): array
    {
        if ($path === '') {
            return [];
        }

        $segments = [];
        $length = strlen($path);
        $index = 0;

        while ($index < $length) {
            $start = $index;

            while ($index < $length && $path[$index] !== '.' && $path[$index] !== '[') {
                $index++;
            }

            if ($index > $start) {
                $segments[] = substr($path, $start, $index - $start);
            }

            while ($index < $length && $path[$index] === '[') {
                $close = strpos($path, ']', $index + 1);

                if ($close === false) {
                    $segments[] = substr($path, $index + 1);
                    $index = $length;
                    break;
                }

                $segments[] = substr($path, $index + 1, $close - $index - 1);
                $index = $close + 1;
            }

            if ($index < $length && $path[$index] === '.') {
                $index++;
            } elseif ($index < $length && $path[$index] !== '[') {
                $index++;
            }
        }

        return $segments;
    }

    public static function append(string $path, mixed $key): string
    {
        $keyString = is_int($key) || is_string($key) ? (string) $key : '';

        return $path . '[' . $keyString . ']';
    }

    public static function parent(string $path): string
    {
        $dot = strrpos($path, '.');

        return $dot === false ? '' : substr($path, 0, $dot);
    }

    public static function lastSegment(string $path): string
    {
        $dot = strrpos($path, '.');
        $segment = $dot === false ? $path : substr($path, $dot + 1);
        $bracket = strpos($segment, '[');

        return $bracket === false ? $segment : substr($segment, 0, $bracket);
    }
}
