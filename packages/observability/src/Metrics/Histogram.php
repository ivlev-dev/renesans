<?php

declare(strict_types=1);

namespace Renesans\Observability\Metrics;

use InvalidArgumentException;
use Renesans\Observability\Metrics\Internal\HistogramState;
use Renesans\Observability\Metrics\Internal\MetricValidator;

final class Histogram implements MetricInterface
{
    public const DEFAULT_BUCKETS = [0.005, 0.01, 0.025, 0.05, 0.1, 0.25, 0.5, 1.0, 2.5, 5.0, 10.0];

    private readonly HistogramState $state;

    /**
     * @var list<float>
     */
    private readonly array $bounds;

    /**
     * @var list<string>
     */
    private readonly array $leLabels;

    private readonly string $header;

    /**
     * @var array<string, string>
     */
    private array $labels = [];

    private ?string $seriesKey = null;


    private ?string $emptyBody = null;

    /**
     * @param array<array-key, mixed> $buckets
     */
    public function __construct(
        private readonly string $name,
        private readonly string $help = '',
        array $buckets = self::DEFAULT_BUCKETS,
        int $maxSeries = 10_000,
    ) {
        MetricValidator::validateName($name);

        if ($maxSeries < 1) {
            throw new InvalidArgumentException('Metric maxSeries must be at least 1');
        }

        $this->bounds = self::validateBuckets($buckets);
        $this->state = new HistogramState($maxSeries);
        $this->header = ($help === ''
            ? '# HELP ' . $name
            : '# HELP ' . $name . ' ' . MetricValidator::escapeHelp($help))
            . "\n# TYPE " . $name . " histogram\n";
        $leLabels = [];

        foreach ($this->bounds as $bound) {
            $leLabels[] = MetricValidator::formatFloat($bound);
        }

        $leLabels[] = '+Inf';
        $this->leLabels = $leLabels;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function help(): string
    {
        return $this->help;
    }

    /**
     * @return list<float>
     */
    public function buckets(): array
    {
        return $this->bounds;
    }

    /**
     * @param array<string, string> $labels
     */
    public function withLabels(array $labels): self
    {
        if ($labels === []) {
            throw new InvalidArgumentException('Labels must not be empty');
        }

        $state = $this->state;

        if ($state->labelNames !== null && $this->labels === []) {
            $ordered = MetricValidator::validateLabelsAndAlign($labels, $state->labelNames, ['le'], $this->name);
        } else {
            $validated = MetricValidator::validateLabels($labels, ['le']);

            if ($state->labelNames === null) {
                if (isset($state->series[''])) {
                    throw new InvalidArgumentException(
                        "Metric '{$this->name}' already has an unlabeled series and cannot be labeled",
                    );
                }

                $state->labelNames = array_keys($validated);

                if ($this->labels === []) {
                    $ordered = $validated;
                } else {
                    $merged = array_merge($this->labels, $validated);
                    $ordered = MetricValidator::alignLabels($merged, $state->labelNames, $this->name);
                }
            } else {
                $merged = array_merge($this->labels, $validated);
                $ordered = MetricValidator::alignLabels($merged, $state->labelNames, $this->name);
            }
        }

        $clone = clone $this;
        $clone->labels = $ordered;
        $clone->seriesKey = MetricValidator::seriesKey($ordered);

        return $clone;
    }

    public function observe(float $value): self
    {
        MetricValidator::assertFinite($value, 'Histogram observation');

        $key = $this->resolveWriteKey();

        if (!isset($this->state->series[$key])) {
            $this->state->series[$key] = [
                'labels' => $this->labels,
                'sum' => 0.0,
                'count' => 0,
                'buckets' => array_fill(0, count($this->bounds) + 1, 0),
                'rendered' => MetricValidator::renderLabels($this->labels),
            ];
        }

        $bucket = count($this->bounds);
        $index = 0;

        foreach ($this->bounds as $bound) {
            if ($value <= $bound) {
                $bucket = $index;
                break;
            }

            $index++;
        }

        $series = &$this->state->series[$key];
        $series['sum'] += $value;
        $series['count']++;
        $series['buckets'][$bucket]++;
        unset($series);

        return $this;
    }

    public function sum(): float
    {
        $series = $this->currentSeries();

        return $series['sum'] ?? 0.0;
    }

    public function count(): int
    {
        $series = $this->currentSeries();

        return $series['count'] ?? 0;
    }

    public function reset(): void
    {
        $this->state->series = [];
        $this->state->labelNames = null;
    }

    public function render(): string
    {
        $output = $this->header;

        if ($this->state->series === []) {
            if ($this->state->labelNames === null) {
                if ($this->emptyBody === null) {
                    $this->emptyBody = $this->renderSeries(
                        '',
                        0.0,
                        0,
                        array_fill(0, count($this->bounds) + 1, 0),
                    );
                }

                $output .= $this->emptyBody;
            }

            return $output;
        }

        foreach ($this->state->series as $series) {
            $output .= $this->renderSeries(
                $series['rendered'],
                $series['sum'],
                $series['count'],
                $series['buckets'],
            );
        }

        return $output;
    }

    /**
     * @return array{labels: array<string, string>, sum: float, count: int, buckets: array<int, int>, rendered: string}|null
     */
    private function currentSeries(): ?array
    {
        if ($this->labels !== []) {
            $key = $this->seriesKey;

            if ($key === null) {
                $labelNames = $this->state->labelNames ?? array_keys($this->labels);
                $key = MetricValidator::seriesKey(MetricValidator::orderLabels($this->labels, $labelNames));
            }

            return $this->state->series[$key] ?? null;
        }

        if ($this->state->labelNames !== null) {
            return null;
        }

        return $this->state->series[''] ?? null;
    }

    /**
     * @param array<int, int> $bucketCounts
     */
    private function renderSeries(string $renderedLabels, float $sum, int $count, array $bucketCounts): string
    {
        $output = '';
        $cumulative = 0;
        $prefix = $this->name . '_bucket';
        $labelPrefix = $renderedLabels === '' ? '' : substr($renderedLabels, 0, -1) . ',';

        foreach ($this->leLabels as $index => $leLabel) {
            $cumulative += $bucketCounts[$index] ?? 0;
            $output .= $prefix
                . ($labelPrefix === ''
                    ? '{le="' . $leLabel . '"}'
                    : $labelPrefix . 'le="' . $leLabel . '"}')
                . ' ' . $cumulative . "\n";
        }

        $output .= $this->name . '_sum' . $renderedLabels . ' ' . MetricValidator::formatFloat($sum) . "\n";
        $output .= $this->name . '_count' . $renderedLabels . ' ' . $count . "\n";

        return $output;
    }

    private function resolveWriteKey(): string
    {
        $key = $this->resolveSeriesKey();

        if ($this->labels === [] || isset($this->state->series[$key])) {
            return $key;
        }

        $limited = MetricValidator::limitLabels($this->labels, $this->state->series, $this->state->maxSeries);

        if ($limited === $this->labels) {
            return $key;
        }

        $this->labels = $limited;
        $this->seriesKey = MetricValidator::seriesKey($limited);

        return $this->seriesKey;
    }

    private function resolveSeriesKey(): string
    {
        if ($this->labels !== []) {
            if ($this->state->labelNames === null) {
                $this->state->labelNames = array_keys($this->labels);
            }

            if ($this->seriesKey === null) {
                $ordered = MetricValidator::orderLabels($this->labels, $this->state->labelNames);
                $this->labels = $ordered;
                $this->seriesKey = MetricValidator::seriesKey($ordered);
            }

            return $this->seriesKey;
        }

        if ($this->state->labelNames !== null) {
            throw new InvalidArgumentException("Metric '{$this->name}' requires labels; use withLabels()");
        }

        return '';
    }

    /**
     * @param array<array-key, mixed> $buckets
     * @return list<float>
     */
    private static function validateBuckets(array $buckets): array
    {
        if ($buckets === []) {
            throw new InvalidArgumentException('Histogram must have at least one bucket');
        }

        $validated = [];
        $previous = null;

        foreach ($buckets as $bucket) {
            if (!is_int($bucket) && !is_float($bucket)) {
                throw new InvalidArgumentException('Histogram bucket bounds must be numbers');
            }

            $bound = (float) $bucket;

            if (!is_finite($bound) || $bound <= 0.0) {
                throw new InvalidArgumentException('Histogram bucket bounds must be positive finite numbers');
            }

            if ($previous !== null && $bound <= $previous) {
                throw new InvalidArgumentException('Histogram bucket bounds must be strictly increasing');
            }

            $validated[] = $bound;
            $previous = $bound;
        }

        return $validated;
    }
}
