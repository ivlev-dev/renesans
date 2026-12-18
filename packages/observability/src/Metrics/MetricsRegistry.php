<?php

declare(strict_types=1);

namespace Renesans\Observability\Metrics;

use InvalidArgumentException;

final class MetricsRegistry
{
    /**
     * @var array<string, MetricInterface>
     */
    private array $metrics = [];

    public function register(MetricInterface $metric): self
    {
        $name = $metric->name();

        if (isset($this->metrics[$name])) {
            if ($this->metrics[$name] === $metric) {
                return $this;
            }

            throw new InvalidArgumentException("Metric '$name' is already registered");
        }

        $this->metrics[$name] = $metric;

        return $this;
    }

    public function counter(string $name, string $help = ''): Counter
    {
        $existing = $this->metrics[$name] ?? null;

        if ($existing !== null) {
            if ($existing instanceof Counter) {
                return $existing;
            }

            throw new InvalidArgumentException("Metric '$name' is already registered with a different type");
        }

        $metric = new Counter($name, $help);
        $this->metrics[$name] = $metric;

        return $metric;
    }

    public function gauge(string $name, string $help = ''): Gauge
    {
        $existing = $this->metrics[$name] ?? null;

        if ($existing !== null) {
            if ($existing instanceof Gauge) {
                return $existing;
            }

            throw new InvalidArgumentException("Metric '$name' is already registered with a different type");
        }

        $metric = new Gauge($name, $help);
        $this->metrics[$name] = $metric;

        return $metric;
    }

    /**
     * @param array<array-key, mixed> $buckets
     */
    public function histogram(string $name, string $help = '', array $buckets = Histogram::DEFAULT_BUCKETS): Histogram
    {
        $existing = $this->metrics[$name] ?? null;

        if ($existing !== null) {
            if ($existing instanceof Histogram) {
                return $existing;
            }

            throw new InvalidArgumentException("Metric '$name' is already registered with a different type");
        }

        $metric = new Histogram($name, $help, $buckets);
        $this->metrics[$name] = $metric;

        return $metric;
    }

    public function get(string $name): ?MetricInterface
    {
        return $this->metrics[$name] ?? null;
    }

    public function has(string $name): bool
    {
        return isset($this->metrics[$name]);
    }

    /**
     * @return array<string, MetricInterface>
     */
    public function all(): array
    {
        return $this->metrics;
    }

    public function render(): string
    {
        if ($this->metrics === []) {
            return '';
        }

        $output = '';

        foreach ($this->metrics as $metric) {
            $output .= $metric->render();
        }

        return $output;
    }

    public function reset(): void
    {
        foreach ($this->metrics as $metric) {
            $metric->reset();
        }
    }
}
