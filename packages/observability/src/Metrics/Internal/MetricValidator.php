<?php

declare(strict_types=1);

namespace Renesans\Observability\Metrics\Internal;

use InvalidArgumentException;

final class MetricValidator
{
    private const NAME_PATTERN = '/^[a-zA-Z_:][a-zA-Z0-9_:]*$/D';

    private const LABEL_NAME_PATTERN = '/^[a-zA-Z_][a-zA-Z0-9_]*$/D';


    public static function validateName(string $name): string
    {
        if ($name === '' || preg_match(self::NAME_PATTERN, $name) !== 1) {
            throw new InvalidArgumentException("Invalid metric name: '$name'");
        }

        if (str_starts_with($name, '__')) {
            throw new InvalidArgumentException("Metric name must not start with '__': '$name'");
        }

        return $name;
    }

    /**
     * @param array<array-key, mixed> $labels
     * @param list<string> $reserved
     * @return array<string, string>
     */
    public static function validateLabels(array $labels, array $reserved = []): array
    {
        $validated = [];
        $hasReserved = $reserved !== [];

        foreach ($labels as $name => $value) {
            if (!is_string($name) || $name === '' || preg_match(self::LABEL_NAME_PATTERN, $name) !== 1) {
                throw new InvalidArgumentException("Invalid label name: '" . (string) $name . "'");
            }

            if (str_starts_with($name, '__')) {
                throw new InvalidArgumentException("Label name must not start with '__': '$name'");
            }

            if ($hasReserved && in_array($name, $reserved, true)) {
                throw new InvalidArgumentException("Label name is reserved: '$name'");
            }

            if (!is_string($value)) {
                throw new InvalidArgumentException("Label value for '$name' must be a string");
            }

            if (preg_match('/[\x80-\xFF]/', $value) === 1 && preg_match('//u', $value) !== 1) {
                throw new InvalidArgumentException("Label value for '$name' must be valid UTF-8");
            }

            $validated[$name] = $value;
        }

        return $validated;
    }

    /**
     * @param array<array-key, mixed> $labels
     * @param list<string> $labelNames
     * @param list<string> $reserved
     * @return array<string, string>
     */
    public static function validateLabelsAndAlign(array $labels, array $labelNames, array $reserved, string $metric): array
    {
        $hasReserved = $reserved !== [];
        $sameOrder = true;
        $index = 0;
        $expected = count($labelNames);

        foreach ($labels as $name => $value) {
            if (!is_string($name) || $name === '' || preg_match(self::LABEL_NAME_PATTERN, $name) !== 1) {
                throw new InvalidArgumentException("Invalid label name: '" . (string) $name . "'");
            }

            if (str_starts_with($name, '__')) {
                throw new InvalidArgumentException("Label name must not start with '__': '$name'");
            }

            if ($hasReserved && in_array($name, $reserved, true)) {
                throw new InvalidArgumentException("Label name is reserved: '$name'");
            }

            if (!is_string($value)) {
                throw new InvalidArgumentException("Label value for '$name' must be a string");
            }

            if (preg_match('/[\x80-\xFF]/', $value) === 1 && preg_match('//u', $value) !== 1) {
                throw new InvalidArgumentException("Label value for '$name' must be valid UTF-8");
            }

            if ($sameOrder && (($labelNames[$index] ?? null) !== $name)) {
                $sameOrder = false;
            }

            $index++;
        }

        if ($sameOrder && $index === $expected) {
            /** @var array<string, string> $labels */
            return $labels;
        }

        if ($index !== $expected) {
            throw new InvalidArgumentException("Metric '$metric' expects labels: " . implode(', ', $labelNames));
        }

        $ordered = [];

        foreach ($labelNames as $labelName) {
            if (!array_key_exists($labelName, $labels)) {
                throw new InvalidArgumentException("Metric '$metric' expects label: $labelName");
            }

            $ordered[$labelName] = (string) $labels[$labelName];
        }

        return $ordered;
    }

    /**
     * @param array<string, string> $labels
     * @return array<string, string>
     */
    public static function wildcardLabels(array $labels): array
    {
        $wildcard = [];

        foreach ($labels as $name => $value) {
            $wildcard[$name] = '*';
        }

        return $wildcard;
    }

    /**
     * @param array<string, string> $labels
     * @param array<array-key, mixed> $series
     * @return array<string, string>
     */
    public static function limitLabels(array $labels, array $series, int $maxSeries): array
    {
        if ($labels === []) {
            return [];
        }

        $wildcard = self::wildcardLabels($labels);
        $wildcardKey = self::seriesKey($wildcard);

        if (!isset($series[$wildcardKey]) && count($series) >= $maxSeries - 1) {
            return $wildcard;
        }

        if (count($series) >= $maxSeries) {
            return $wildcard;
        }

        return $labels;
    }

    /**
     * @param array<string, string> $labels
     * @param list<string> $labelNames
     */
    public static function assertLabelNames(array $labels, array $labelNames, string $metric): void
    {
        $expected = count($labelNames);

        if (count($labels) !== $expected) {
            throw new InvalidArgumentException("Metric '$metric' expects labels: " . implode(', ', $labelNames));
        }

        foreach ($labelNames as $labelName) {
            if (!array_key_exists($labelName, $labels)) {
                throw new InvalidArgumentException("Metric '$metric' expects label: $labelName");
            }
        }
    }

    /**
     * @param array<string, string> $labels
     * @param list<string> $labelNames
     * @return array<string, string>
     */
    public static function orderLabels(array $labels, array $labelNames): array
    {
        $ordered = [];

        foreach ($labelNames as $labelName) {
            $ordered[$labelName] = $labels[$labelName] ?? '';
        }

        return $ordered;
    }

    /**
     * @param array<string, string> $labels
     * @param list<string> $labelNames
     * @return array<string, string>
     */
    public static function alignLabels(array $labels, array $labelNames, string $metric): array
    {
        if (count($labels) !== count($labelNames)) {
            throw new InvalidArgumentException("Metric '$metric' expects labels: " . implode(', ', $labelNames));
        }

        $ordered = [];

        foreach ($labelNames as $labelName) {
            if (!array_key_exists($labelName, $labels)) {
                throw new InvalidArgumentException("Metric '$metric' expects label: $labelName");
            }

            $ordered[$labelName] = $labels[$labelName];
        }

        return $ordered;
    }

    /**
     * @param array<string, string> $labels
     */
    public static function seriesKey(array $labels): string
    {
        return (string) json_encode($labels, JSON_THROW_ON_ERROR);
    }

    public static function assertFinite(float $value, string $name): void
    {
        if (!is_finite($value)) {
            throw new InvalidArgumentException($name . ' must be finite');
        }
    }

    public static function escapeHelp(string $help): string
    {
        $escaped = strtr($help, ['\\' => '\\\\', "\n" => '\\n']);

        return preg_replace('/[\x00-\x09\x0B-\x1F\x7F]/', ' ', $escaped) ?? $escaped;
    }

    public static function escapeLabelValue(string $value): string
    {
        $escaped = strtr($value, ['\\' => '\\\\', '"' => '\\"', "\n" => '\\n']);

        return preg_replace('/[\x00-\x09\x0B-\x1F\x7F]/', ' ', $escaped) ?? $escaped;
    }

    /**
     * @param array<string, string> $labels
     */
    public static function renderLabels(array $labels): string
    {
        if ($labels === []) {
            return '';
        }

        $rendered = '{';
        $first = true;

        foreach ($labels as $name => $value) {
            if (!$first) {
                $rendered .= ',';
            }

            $rendered .= $name . '="' . self::escapeLabelValue($value) . '"';
            $first = false;
        }

        return $rendered . '}';
    }

    public static function formatFloat(float $value): string
    {
        if (is_nan($value)) {
            return 'NaN';
        }

        if ($value === INF) {
            return '+Inf';
        }

        if ($value === -INF) {
            return '-Inf';
        }

        if ($value == 0.0) {
            return '0';
        }

        if ($value > -9_007_199_254_740_992.0 && $value < 9_007_199_254_740_992.0 && $value === (float) (int) $value) {
            return (string) (int) $value;
        }

        $formatted = rtrim(rtrim(sprintf('%.10F', $value), '0'), '.');

        if ($formatted === '-0' || $formatted === '') {
            return '0';
        }

        return $formatted;
    }
}
