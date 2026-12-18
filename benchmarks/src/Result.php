<?php

declare(strict_types=1);

namespace Renesans\Benchmarks;

final class Result
{
    /**
     * @param array<string, mixed> $extra
     */
    public static function emit(string $benchmark, string $runtime, int $ops, float $seconds, array $extra = []): void
    {
        $seconds = max($seconds, PHP_FLOAT_EPSILON);
        $payload = [
            'benchmark' => $benchmark,
            'runtime' => $runtime,
            'ops' => $ops,
            'seconds' => round($seconds, 6),
            'ops_per_sec' => round($ops / $seconds, 2),
        ] + $extra;

        echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), PHP_EOL;
    }

    public static function skipped(string $benchmark, string $runtime, string $reason): void
    {
        echo json_encode([
            'benchmark' => $benchmark,
            'runtime' => $runtime,
            'skipped' => true,
            'reason' => $reason,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), PHP_EOL;
    }

    /**
     * @param list<string> $argv
     * @return array<string, string|bool>
     */
    public static function parseOptions(array $argv): array
    {
        $options = [];
        foreach (array_slice($argv, 1) as $arg) {
            if (!str_starts_with($arg, '--')) {
                continue;
            }
            $arg = substr($arg, 2);
            if (str_contains($arg, '=')) {
                [$key, $value] = explode('=', $arg, 2);
                $options[$key] = $value;
            } else {
                $options[$arg] = true;
            }
        }

        return $options;
    }

    /**
     * @param array<string, string|bool> $options
     */
    public static function intOption(array $options, string $key, int $default): int
    {
        if (!isset($options[$key]) || $options[$key] === true) {
            return $default;
        }
        $value = filter_var($options[$key], FILTER_VALIDATE_INT);
        if ($value === false || $value < 0) {
            throw new \InvalidArgumentException("Option --{$key} must be a non-negative integer");
        }

        return $value;
    }

    /**
     * @param array<string, string|bool> $options
     */
    public static function stringOption(array $options, string $key, string $default): string
    {
        if (!isset($options[$key]) || $options[$key] === true) {
            return $default;
        }

        return (string) $options[$key];
    }
}
