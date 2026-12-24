<?php

declare(strict_types=1);

namespace Renesans\Observability\Tests\Metrics;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Observability\Metrics\Counter;
use Renesans\Observability\Metrics\Gauge;
use Renesans\Observability\Metrics\Histogram;
use Renesans\Observability\Metrics\MetricsRegistry;

final class MetricsTest extends TestCase
{
    #[Test]
    public function counterIncrementsAndRenders(): void
    {
        $counter = new Counter('requests_total', 'Total requests');
        self::assertSame('requests_total', $counter->name());
        self::assertSame('Total requests', $counter->help());

        $counter->inc();
        $counter->inc(2.5);

        self::assertSame(3.5, $counter->value());
        self::assertSame(
            "# HELP requests_total Total requests\n"
            . "# TYPE requests_total counter\n"
            . "requests_total 3.5\n",
            $counter->render(),
        );
    }

    #[Test]
    public function unlabeledCounterRendersZeroInitially(): void
    {
        $counter = new Counter('events_total');

        self::assertSame(0.0, $counter->value());
        self::assertSame(
            "# HELP events_total\n# TYPE events_total counter\nevents_total 0\n",
            $counter->render(),
        );
    }

    #[Test]
    public function counterRejectsNegativeAndNonFiniteIncrements(): void
    {
        $counter = new Counter('requests_total');

        try {
            $counter->inc(-1.0);
            self::fail('Negative increment must fail');
        } catch (InvalidArgumentException) {
            self::assertSame(0.0, $counter->value());
        }

        $this->expectException(InvalidArgumentException::class);
        $counter->inc(INF);
    }

    #[Test]
    public function invalidMetricNamesAreRejected(): void
    {
        foreach (['', 'bad-name', '1abc', '__internal', 'foo bar'] as $name) {
            try {
                new Counter($name);
                self::fail("Name '$name' must be rejected");
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function gaugeSetIncDecAndRender(): void
    {
        $gauge = new Gauge('queue_size', 'Queue size');
        $gauge->set(10.0);
        $gauge->inc(2.0);
        $gauge->dec(0.5);

        self::assertSame(11.5, $gauge->value());
        self::assertSame(
            "# HELP queue_size Queue size\n"
            . "# TYPE queue_size gauge\n"
            . "queue_size 11.5\n",
            $gauge->render(),
        );

        $gauge->set(0.0);
        self::assertStringContainsString("queue_size 0\n", $gauge->render());
    }

    #[Test]
    public function gaugeRejectsNonFiniteValues(): void
    {
        $gauge = new Gauge('queue_size');

        $this->expectException(InvalidArgumentException::class);
        $gauge->set(NAN);
    }

    #[Test]
    public function histogramObservesAndRendersBucketsSumAndCount(): void
    {
        $histogram = new Histogram('duration_seconds', 'Duration', [0.1, 0.5, 1.0]);
        self::assertSame([0.1, 0.5, 1.0], $histogram->buckets());

        foreach ([0.05, 0.2, 0.2, 1.0, 2.0] as $value) {
            $histogram->observe($value);
        }

        self::assertSame(5, $histogram->count());
        self::assertEqualsWithDelta(3.45, $histogram->sum(), 0.0000001);
        self::assertSame(
            "# HELP duration_seconds Duration\n"
            . "# TYPE duration_seconds histogram\n"
            . "duration_seconds_bucket{le=\"0.1\"} 1\n"
            . "duration_seconds_bucket{le=\"0.5\"} 3\n"
            . "duration_seconds_bucket{le=\"1\"} 4\n"
            . "duration_seconds_bucket{le=\"+Inf\"} 5\n"
            . "duration_seconds_sum 3.45\n"
            . "duration_seconds_count 5\n",
            $histogram->render(),
        );
    }

    #[Test]
    public function histogramUsesDefaultBucketsAndRendersEmptyZeroSeries(): void
    {
        $histogram = new Histogram('http_duration_seconds', 'HTTP duration');

        self::assertSame(Histogram::DEFAULT_BUCKETS, $histogram->buckets());
        $rendered = $histogram->render();

        self::assertStringContainsString('http_duration_seconds_bucket{le="0.005"} 0', $rendered);
        self::assertStringContainsString('http_duration_seconds_bucket{le="+Inf"} 0', $rendered);
        self::assertStringContainsString("http_duration_seconds_sum 0\n", $rendered);
        self::assertStringContainsString("http_duration_seconds_count 0\n", $rendered);
    }

    #[Test]
    public function histogramValidatesBuckets(): void
    {
        foreach ([[], [0.0], [-1.0, 1.0], [1.0, 1.0], [2.0, 1.0], [0.5, INF]] as $buckets) {
            try {
                new Histogram('bad_histogram', '', $buckets);
                self::fail('Buckets must be rejected');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }

        try {
            new Histogram('bad_histogram', '', ['x']);
            self::fail('Non-numeric bucket must be rejected');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }
    }

    #[Test]
    public function histogramRejectsNonFiniteObservation(): void
    {
        $histogram = new Histogram('duration_seconds');

        $this->expectException(InvalidArgumentException::class);
        $histogram->observe(INF);
    }

    #[Test]
    public function labelsCreateSeparateSeriesAndRender(): void
    {
        $counter = new Counter('http_requests_total', 'Requests');
        $counter->withLabels(['method' => 'GET', 'status' => '200'])->inc();
        $counter->withLabels(['method' => 'POST', 'status' => '201'])->inc();
        $counter->withLabels(['method' => 'POST', 'status' => '201'])->inc(2.0);

        self::assertSame(1.0, $counter->withLabels(['method' => 'GET', 'status' => '200'])->value());
        self::assertSame(3.0, $counter->withLabels(['method' => 'POST', 'status' => '201'])->value());
        self::assertSame(4.0, $counter->value());
        self::assertSame(
            "# HELP http_requests_total Requests\n"
            . "# TYPE http_requests_total counter\n"
            . "http_requests_total{method=\"GET\",status=\"200\"} 1\n"
            . "http_requests_total{method=\"POST\",status=\"201\"} 3\n",
            $counter->render(),
        );
    }

    #[Test]
    public function labelOrderFollowsFirstLabelSet(): void
    {
        $gauge = new Gauge('connections', 'Connections');
        $gauge->withLabels(['b' => '2', 'a' => '1'])->set(5.0);

        self::assertStringContainsString('connections{b="2",a="1"} 5', $gauge->render());

        $gauge->withLabels(['a' => '1', 'b' => '3'])->set(7.0);
        self::assertStringContainsString('connections{b="3",a="1"} 7', $gauge->render());
    }

    #[Test]
    public function labelsValidateNamesValuesAndCardinalityShape(): void
    {
        $counter = new Counter('requests_total', 'Requests');

        foreach ([
            ['' => 'x'],
            ['bad-name' => 'x'],
            ['__reserved' => 'x'],
            ['valid' => 123],
            ['valid' => "\xFF"],
        ] as $labels) {
            try {
                (new \ReflectionMethod($counter, 'withLabels'))->invoke($counter, $labels);
                self::fail('Invalid labels must be rejected');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }

        $counter->withLabels(['method' => 'GET']);

        try {
            $counter->withLabels(['method' => 'GET', 'extra' => '1']);
            self::fail('Extra label must be rejected');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        try {
            $counter->withLabels(['other' => 'GET']);
            self::fail('Different label name must be rejected');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }
    }

    #[Test]
    public function unlabeledAndLabeledSeriesCannotBeMixed(): void
    {
        $counter = new Counter('requests_total');
        $counter->inc();

        $this->expectException(InvalidArgumentException::class);
        $counter->withLabels(['method' => 'GET']);
    }

    #[Test]
    public function rootHandleCannotBeIncrementedWhenLabelsAreUsed(): void
    {
        $counter = new Counter('requests_total');
        $counter->withLabels(['method' => 'GET'])->inc();

        $this->expectException(InvalidArgumentException::class);
        $counter->inc();
    }

    #[Test]
    public function labelsAndHelpAreEscaped(): void
    {
        $counter = new Counter('messages_total', "Line1\nLine2\\Path");
        $counter->withLabels(['text' => "say \"hi\"\\path\nend"])->inc();

        self::assertSame(
            '# HELP messages_total Line1\nLine2\\\\Path' . "\n"
            . "# TYPE messages_total counter\n"
            . 'messages_total{text="say \"hi\"\\\\path\nend"} 1' . "\n",
            $counter->render(),
        );
    }

    #[Test]
    public function histogramWithLabelsAndReservedLeLabel(): void
    {
        $histogram = new Histogram('request_duration_seconds', 'Duration', [0.5, 1.0]);
        $labeled = $histogram->withLabels(['method' => 'GET', 'route' => '/users/{id}']);
        $labeled->observe(0.25);
        $labeled->observe(0.75);

        self::assertSame(2, $labeled->count());
        self::assertEqualsWithDelta(1.0, $labeled->sum(), 0.0000001);
        $rendered = $histogram->render();

        self::assertStringContainsString('request_duration_seconds_bucket{method="GET",route="/users/{id}",le="0.5"} 1', $rendered);
        self::assertStringContainsString('request_duration_seconds_bucket{method="GET",route="/users/{id}",le="1"} 2', $rendered);
        self::assertStringContainsString('request_duration_seconds_bucket{method="GET",route="/users/{id}",le="+Inf"} 2', $rendered);
        self::assertStringContainsString('request_duration_seconds_sum{method="GET",route="/users/{id}"} 1', $rendered);
        self::assertStringContainsString('request_duration_seconds_count{method="GET",route="/users/{id}"} 2', $rendered);

        $this->expectException(InvalidArgumentException::class);
        $histogram->withLabels(['le' => '1']);
    }

    #[Test]
    public function registryRegistersFactoriesRendersAndResets(): void
    {
        $registry = new MetricsRegistry();
        $counter = $registry->counter('requests_total', 'Requests');
        self::assertSame($counter, $registry->counter('requests_total', 'Requests'));
        $gauge = $registry->gauge('active', 'Active');
        $histogram = $registry->histogram('latency', 'Latency', [0.1, 1.0]);

        self::assertTrue($registry->has('requests_total'));
        self::assertSame($counter, $registry->get('requests_total'));
        self::assertCount(3, $registry->all());

        $counter->inc();
        $gauge->set(3.0);
        $histogram->observe(0.05);

        $rendered = $registry->render();
        self::assertStringContainsString("requests_total 1\n", $rendered);
        self::assertStringContainsString("active 3\n", $rendered);
        self::assertStringContainsString("latency_count 1\n", $rendered);

        $registry->reset();
        $rendered = $registry->render();
        self::assertStringContainsString("requests_total 0\n", $rendered);
        self::assertStringContainsString("active 0\n", $rendered);
        self::assertStringContainsString("latency_count 0\n", $rendered);
    }

    #[Test]
    public function registryRejectsDuplicateAndTypeMismatch(): void
    {
        $registry = new MetricsRegistry();
        $registry->counter('requests_total');

        try {
            $registry->register(new Gauge('requests_total'));
            self::fail('Duplicate metric must be rejected');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        $this->expectException(InvalidArgumentException::class);
        $registry->gauge('requests_total');
    }

    #[Test]
    public function emptyRegistryRendersEmptyString(): void
    {
        self::assertSame('', new MetricsRegistry()->render());
    }

    #[Test]
    public function labeledMetricRendersHeaderOnlyWithoutSeries(): void
    {
        $counter = new Counter('requests_total', 'Requests');
        $counter->withLabels(['method' => 'GET']);

        self::assertSame(
            "# HELP requests_total Requests\n# TYPE requests_total counter\n",
            $counter->render(),
        );
    }

    #[Test]
    public function labelsMustBeValidUtf8AndAlignArbitraryOrder(): void
    {
        $counter = new Counter('requests_total', 'Requests');

        try {
            $counter->withLabels(['valid' => "\xC3\x28"]);
            self::fail('Invalid UTF-8 sequence must be rejected');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        $first = $counter->withLabels(['method' => 'GET', 'status' => '200']);
        $first->inc();
        $second = $counter->withLabels(['status' => '200', 'method' => 'GET']);
        self::assertSame(1.0, $second->value());
        $second->inc();

        self::assertSame(2.0, $counter->value());
        self::assertStringContainsString('requests_total{method="GET",status="200"} 2', $counter->render());
    }

    #[Test]
    public function unicodeLabelValuesAndFastIntegerRenderingWork(): void
    {
        $counter = new Counter('events_total');
        $counter->withLabels(['name' => 'привет'])->inc(2);

        $rendered = $counter->render();
        $offset = strpos($rendered, 'events_total{');
        self::assertNotFalse($offset);
        self::assertSame("events_total{name=\"привет\"} 2\n", substr($rendered, $offset));

        $gauge = new Gauge('temperature');
        $gauge->set(-5.0);
        self::assertStringContainsString("temperature -5\n", $gauge->render());
    }

    #[Test]
    public function labeledSeriesCardinalityIsBoundedWithWildcardOverflow(): void
    {
        $counter = new Counter('events_total', '', 3);

        foreach (['a', 'b', 'c', 'd', 'e'] as $value) {
            $counter->withLabels(['route' => $value])->inc();
        }

        $rendered = $counter->render();
        self::assertStringContainsString('events_total{route="a"} 1', $rendered);
        self::assertStringContainsString('events_total{route="b"} 1', $rendered);
        self::assertStringContainsString('events_total{route="*"} 3', $rendered);
        self::assertStringNotContainsString('route="c"', $rendered);
        self::assertStringNotContainsString('route="d"', $rendered);
        self::assertSame(3, substr_count($rendered, "\n") - 2);
        self::assertSame(5.0, $counter->value());

        $gauge = new Gauge('connections', '', 2);
        $gauge->withLabels(['user' => 'a'])->inc(1.0);
        $gauge->withLabels(['user' => 'b'])->inc(2.0);
        $gauge->withLabels(['user' => 'c'])->inc(3.0);
        $gaugeRendered = $gauge->render();
        self::assertStringContainsString('connections{user="a"} 1', $gaugeRendered);
        self::assertStringContainsString('connections{user="*"} 5', $gaugeRendered);
        self::assertStringNotContainsString('user="b"', $gaugeRendered);
        self::assertSame(2, substr_count($gaugeRendered, "\n") - 2);

        $histogram = new Histogram('latency', '', [0.5, 1.0], 2);
        $histogram->withLabels(['route' => 'a'])->observe(0.1);
        $histogram->withLabels(['route' => 'b'])->observe(0.2);
        $histogram->withLabels(['route' => 'c'])->observe(0.3);
        $histogramRendered = $histogram->render();
        self::assertStringContainsString('latency_count{route="a"} 1', $histogramRendered);
        self::assertStringContainsString('latency_count{route="*"} 2', $histogramRendered);
        self::assertStringNotContainsString('route="b"', $histogramRendered);

        foreach ([0, -1] as $invalid) {
            try {
                new Counter('invalid_max', '', $invalid);
                self::fail('maxSeries must be positive');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function labeledHandleWorksAfterReset(): void
    {
        $counter = new Counter('requests_total');
        $labeled = $counter->withLabels(['method' => 'GET']);
        $labeled->inc();
        $counter->reset();

        $labeled->inc();

        self::assertSame(1.0, $labeled->value());
        self::assertStringContainsString('requests_total{method="GET"} 1', $counter->render());

        try {
            $counter->inc();
            self::fail('Unlabeled increment must fail after labeled handle restored labels');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }
    }
}
