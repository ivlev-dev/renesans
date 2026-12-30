<?php

declare(strict_types=1);

namespace Renesans\Benchmarks;

final class Stats
{
    /**
     * @param list<int|float> $values
     */
    public static function median(array $values): float
    {
        $count = count($values);

        if ($count === 0) {
            return 0.0;
        }

        $sorted = array_map(static fn (int|float $value): float => (float) $value, $values);
        sort($sorted, SORT_NUMERIC);
        $middle = intdiv($count, 2);

        if ($count % 2 === 1) {
            return $sorted[$middle];
        }

        return ($sorted[$middle - 1] + $sorted[$middle]) / 2.0;
    }

    /**
     * @param list<int|float> $values
     */
    public static function mean(array $values): float
    {
        $count = count($values);

        if ($count === 0) {
            return 0.0;
        }

        return array_sum(array_map(static fn (int|float $value): float => (float) $value, $values)) / $count;
    }

    /**
     * @param list<int|float> $values
     */
    public static function stdev(array $values): float
    {
        $count = count($values);

        if ($count < 2) {
            return 0.0;
        }

        $mean = self::mean($values);
        $sum = 0.0;

        foreach ($values as $value) {
            $delta = (float) $value - $mean;
            $sum += $delta * $delta;
        }

        return sqrt($sum / ($count - 1));
    }

    /**
     * @param list<int|float> $values
     */
    public static function coefficientOfVariationPercent(array $values): float
    {
        $mean = self::mean($values);

        if ($mean == 0.0) {
            return 0.0;
        }

        return self::stdev($values) / $mean * 100.0;
    }

    /**
     * @param list<int|float> $values
     */
    public static function percentile(array $values, float $percentile): float
    {
        $count = count($values);

        if ($count === 0) {
            return 0.0;
        }

        $sorted = array_map(static fn (int|float $value): float => (float) $value, $values);
        sort($sorted, SORT_NUMERIC);
        $index = (int) floor(($count - 1) * max(0.0, min(1.0, $percentile)));

        return $sorted[$index];
    }

    /**
     * @param list<int|float> $values
     * @return array{min: float, max: float, median: float, mean: float, stdev: float, stdev_percent: float}
     */
    public static function summary(array $values): array
    {
        $floats = array_map(static fn (int|float $value): float => (float) $value, $values);

        if ($floats === []) {
            return [
                'min' => 0.0,
                'max' => 0.0,
                'median' => 0.0,
                'mean' => 0.0,
                'stdev' => 0.0,
                'stdev_percent' => 0.0,
            ];
        }

        return [
            'min' => min($floats),
            'max' => max($floats),
            'median' => self::median($floats),
            'mean' => self::mean($floats),
            'stdev' => self::stdev($floats),
            'stdev_percent' => self::coefficientOfVariationPercent($floats),
        ];
    }
}
