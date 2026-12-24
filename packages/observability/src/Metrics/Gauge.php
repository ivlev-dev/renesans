<?php

declare(strict_types=1);

namespace Renesans\Observability\Metrics;

use InvalidArgumentException;
use Renesans\Observability\Metrics\Internal\GaugeState;
use Renesans\Observability\Metrics\Internal\MetricValidator;

final class Gauge implements MetricInterface
{
    private readonly GaugeState $state;

    /**
     * @var array<string, string>
     */
    private array $labels = [];

    private ?string $seriesKey = null;


    private readonly string $header;

    public function __construct(
        private readonly string $name,
        private readonly string $help = '',
        int $maxSeries = 10_000,
    ) {
        MetricValidator::validateName($name);

        if ($maxSeries < 1) {
            throw new InvalidArgumentException('Metric maxSeries must be at least 1');
        }

        $this->state = new GaugeState($maxSeries);
        $this->header = ($help === ''
            ? '# HELP ' . $name
            : '# HELP ' . $name . ' ' . MetricValidator::escapeHelp($help))
            . "\n# TYPE " . $name . " gauge\n";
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
     * @param array<string, string> $labels
     */
    public function withLabels(array $labels): self
    {
        if ($labels === []) {
            throw new InvalidArgumentException('Labels must not be empty');
        }

        $state = $this->state;

        if ($state->labelNames !== null && $this->labels === []) {
            $ordered = MetricValidator::validateLabelsAndAlign($labels, $state->labelNames, [], $this->name);
        } else {
            $validated = MetricValidator::validateLabels($labels, []);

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

    public function set(float $value): self
    {
        MetricValidator::assertFinite($value, 'Gauge value');
        $key = $this->resolveWriteKey();
        $this->writeValue($key, $value);

        return $this;
    }

    public function inc(float $amount = 1.0): self
    {
        MetricValidator::assertFinite($amount, 'Gauge increment');
        $key = $this->resolveWriteKey();
        $series = $this->state->series;

        if (!isset($series[$key])) {
            $this->writeValue($key, $amount);

            return $this;
        }

        $this->state->series[$key]['value'] += $amount;

        return $this;
    }

    public function dec(float $amount = 1.0): self
    {
        MetricValidator::assertFinite($amount, 'Gauge decrement');
        $key = $this->resolveWriteKey();
        $series = $this->state->series;

        if (!isset($series[$key])) {
            $this->writeValue($key, -$amount);

            return $this;
        }

        $this->state->series[$key]['value'] -= $amount;

        return $this;
    }

    public function value(): float
    {
        if ($this->labels !== []) {
            $key = $this->seriesKey;

            if ($key === null) {
                $labelNames = $this->state->labelNames ?? array_keys($this->labels);
                $key = MetricValidator::seriesKey(MetricValidator::orderLabels($this->labels, $labelNames));
            }

            return $this->state->series[$key]['value'] ?? 0.0;
        }

        if ($this->state->labelNames !== null) {
            $sum = 0.0;

            foreach ($this->state->series as $series) {
                $sum += $series['value'];
            }

            return $sum;
        }

        return $this->state->series['']['value'] ?? 0.0;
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
                $output .= $this->name . " 0\n";
            }

            return $output;
        }

        foreach ($this->state->series as $series) {
            $output .= $this->name
                . $series['rendered']
                . ' ' . MetricValidator::formatFloat($series['value']) . "\n";
        }

        return $output;
    }

    private function writeValue(string $key, float $value): void
    {
        $series = $this->state->series;

        if (!isset($series[$key])) {
            $this->state->series[$key] = [
                'labels' => $this->labels,
                'value' => $value,
                'rendered' => MetricValidator::renderLabels($this->labels),
            ];

            return;
        }

        $this->state->series[$key]['value'] = $value;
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
}
