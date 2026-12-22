<?php

declare(strict_types=1);

namespace Renesans\Observability\Tests\Tracing;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Http\Message\ServerRequest;
use Renesans\Observability\Tracing\SpanContext;
use Renesans\Observability\Tracing\TraceContext;
use Renesans\Observability\Tracing\TraceContextPropagator;

final class TraceContextTest extends TestCase
{
    private const TRACE_ID = '4bf92f3577b34da6a3ce929d0e0e4736';

    private const SPAN_ID = '00f067aa0ba902b7';

    #[Test]
    public function parsesAndFormatsValidTraceparent(): void
    {
        $context = TraceContext::parse('00-' . self::TRACE_ID . '-' . self::SPAN_ID . '-01');

        self::assertInstanceOf(SpanContext::class, $context);
        self::assertSame(self::TRACE_ID, $context->traceId);
        self::assertSame(self::SPAN_ID, $context->spanId);
        self::assertSame(1, $context->traceFlags);
        self::assertTrue($context->isSampled());
        self::assertNull($context->traceState);
        self::assertSame('00-' . self::TRACE_ID . '-' . self::SPAN_ID . '-01', TraceContext::format($context));
        self::assertSame(TraceContext::format($context), TraceContext::formatTraceparent($context));
        self::assertSame(TraceContext::format($context), $context->traceparent());
        self::assertTrue(TraceContext::isValidTraceparent('00-' . self::TRACE_ID . '-' . self::SPAN_ID . '-01'));
        self::assertSame(
            $context->traceId,
            TraceContext::parseTraceparent('00-' . self::TRACE_ID . '-' . self::SPAN_ID . '-01')?->traceId,
        );
    }

    #[Test]
    public function parsesUnsampledAndOtherFlags(): void
    {
        $unsampled = TraceContext::parse('00-' . self::TRACE_ID . '-' . self::SPAN_ID . '-00');
        self::assertNotNull($unsampled);
        self::assertFalse($unsampled->isSampled());
        self::assertSame(0, $unsampled->traceFlags);

        $extraFlags = TraceContext::parse('00-' . self::TRACE_ID . '-' . self::SPAN_ID . '-03');
        self::assertNotNull($extraFlags);
        self::assertSame(3, $extraFlags->traceFlags);
        self::assertTrue($extraFlags->isSampled());
        self::assertSame('00-' . self::TRACE_ID . '-' . self::SPAN_ID . '-03', TraceContext::format($extraFlags));
    }

    #[Test]
    public function rejectsInvalidTraceparent(): void
    {
        $invalid = [
            '',
            '00-' . self::TRACE_ID . '-' . self::SPAN_ID,
            '00-' . self::TRACE_ID . '-' . self::SPAN_ID . '-01-extra',
            'ff-' . self::TRACE_ID . '-' . self::SPAN_ID . '-01',
            '01-' . self::TRACE_ID . '-' . self::SPAN_ID . '-01',
            '00-' . strtoupper(self::TRACE_ID) . '-' . self::SPAN_ID . '-01',
            '00-' . str_repeat('0', 32) . '-' . self::SPAN_ID . '-01',
            '00-' . self::TRACE_ID . '-' . str_repeat('0', 16) . '-01',
            '00-' . self::TRACE_ID . '-' . self::SPAN_ID . '-0g',
            '00-' . substr(self::TRACE_ID, 1) . '-' . self::SPAN_ID . '-01',
            ' 00-' . self::TRACE_ID . '-' . self::SPAN_ID . '-01',
            '00-' . self::TRACE_ID . '-' . self::SPAN_ID . '-01 ',
            '00_' . self::TRACE_ID . '_' . self::SPAN_ID . '_01',
        ];

        foreach ($invalid as $header) {
            self::assertNull(TraceContext::parse($header), "Header '$header' must be rejected");
            self::assertFalse(TraceContext::isValidTraceparent($header));
        }
    }

    #[Test]
    public function parsesAndNormalizesValidTraceState(): void
    {
        self::assertSame(
            'rojo=00f067aa0ba902b7,congo=t61rcWkgMzE',
            TraceContext::parseTraceState(' rojo=00f067aa0ba902b7 , congo=t61rcWkgMzE '),
        );
        self::assertSame('vendor@tenant=value', TraceContext::parseTraceState('vendor@tenant=value'));
        self::assertNull(TraceContext::parseTraceState(null));
        self::assertNull(TraceContext::parseTraceState(''));
        self::assertNull(TraceContext::parseTraceState('   '));
        self::assertTrue(TraceContext::isValidTraceState('a=1'));
    }

    #[Test]
    public function rejectsInvalidTraceState(): void
    {
        $invalid = [
            'rojo',
            'rojo=',
            '=value',
            'Rojo=value',
            'rojo=va,',
            'rojo=va=lue',
            'rojo=1,rojo=2',
            'rojo=1,',
            'bad key=1',
            "rojo=va\x7Flue",
            str_repeat('a=1,', 33) . 'a=1',
            'k=' . str_repeat('a', 257),
        ];

        foreach ($invalid as $header) {
            self::assertNull(TraceContext::parseTraceState($header), "State '$header' must be rejected");
            self::assertFalse(TraceContext::isValidTraceState($header));
        }
    }

    #[Test]
    public function parseAttachesValidTraceStateAndIgnoresInvalid(): void
    {
        $context = TraceContext::parse(
            '00-' . self::TRACE_ID . '-' . self::SPAN_ID . '-01',
            'rojo=1,congo=2',
        );

        self::assertSame('rojo=1,congo=2', $context?->traceState);

        $invalidState = TraceContext::parse(
            '00-' . self::TRACE_ID . '-' . self::SPAN_ID . '-01',
            'invalid state',
        );
        self::assertNotNull($invalidState);
        self::assertNull($invalidState->traceState);
    }

    #[Test]
    public function spanContextValidatesInputAndSupportsFlagsAndState(): void
    {
        $context = new SpanContext(self::TRACE_ID, self::SPAN_ID);

        self::assertFalse($context->isSampled());
        self::assertTrue($context->withSampled()->isSampled());
        self::assertSame(1, $context->withSampled()->traceFlags);
        self::assertFalse($context->withSampled()->withSampled(false)->isSampled());
        self::assertSame(3, $context->withTraceFlags(3)->traceFlags);
        self::assertSame('rojo=1', $context->withTraceState('rojo=1')->traceState);

        foreach ([
            [strtoupper(self::TRACE_ID), self::SPAN_ID],
            [self::TRACE_ID, strtoupper(self::SPAN_ID)],
            [str_repeat('0', 32), self::SPAN_ID],
            [self::TRACE_ID, str_repeat('0', 16)],
            ['short', self::SPAN_ID],
        ] as [$traceId, $spanId]) {
            try {
                new SpanContext($traceId, $spanId);
                self::fail('Invalid context must fail');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }

        foreach ([-1, 256] as $flags) {
            try {
                new SpanContext(self::TRACE_ID, self::SPAN_ID, $flags);
                self::fail('Invalid flags must fail');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }

        try {
            new SpanContext(self::TRACE_ID, self::SPAN_ID, 0, 'Invalid State');
            self::fail('Invalid state must fail');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }
    }

    #[Test]
    public function generatesValidContexts(): void
    {
        $context = SpanContext::generate();

        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $context->traceId);
        self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $context->spanId);
        self::assertNotSame(str_repeat('0', 32), $context->traceId);
        self::assertNotSame(str_repeat('0', 16), $context->spanId);
        self::assertTrue($context->isSampled());
        self::assertSame(SpanContext::TRACE_FLAG_SAMPLED, $context->traceFlags);

        $unsampled = SpanContext::generate(false, 'rojo=1');
        self::assertFalse($unsampled->isSampled());
        self::assertSame('rojo=1', $unsampled->traceState);
        self::assertNotSame($context->traceId, SpanContext::generate()->traceId);
    }

    #[Test]
    public function propagatorExtractsFromRequest(): void
    {
        $propagator = new TraceContextPropagator();
        $request = new ServerRequest('GET', '/', [
            'traceparent' => '00-' . self::TRACE_ID . '-' . self::SPAN_ID . '-01',
            'tracestate' => 'rojo=1',
        ]);

        $context = $propagator->extract($request);
        self::assertNotNull($context);
        self::assertSame(self::TRACE_ID, $context->traceId);
        self::assertSame(self::SPAN_ID, $context->spanId);
        self::assertSame('rojo=1', $context->traceState);
        self::assertTrue($context->isSampled());

        self::assertNull($propagator->extract(new ServerRequest('GET', '/')));
        self::assertNull($propagator->extract(new ServerRequest('GET', '/', ['traceparent' => 'invalid'])));
        self::assertNull($propagator->extract(new ServerRequest('GET', '/', ['traceparent' => '00-' . str_repeat('0', 32) . '-' . self::SPAN_ID . '-01'])));
    }

    #[Test]
    public function propagatorExtractsFromHeadersCaseInsensitively(): void
    {
        $propagator = new TraceContextPropagator();

        $context = $propagator->extractFromHeaders([
            'TraceParent' => '00-' . self::TRACE_ID . '-' . self::SPAN_ID . '-00',
            'TraceState' => 'rojo=1',
        ]);

        self::assertNotNull($context);
        self::assertSame(self::TRACE_ID, $context->traceId);
        self::assertFalse($context->isSampled());
        self::assertSame('rojo=1', $context->traceState);
        self::assertNull($propagator->extractFromHeaders(['x' => 'y']));
    }

    #[Test]
    public function propagatorInjectsAndReplacesHeaders(): void
    {
        $propagator = new TraceContextPropagator();
        $context = new SpanContext(
            self::TRACE_ID,
            self::SPAN_ID,
            SpanContext::TRACE_FLAG_SAMPLED,
            'rojo=1',
        );

        $headers = $propagator->inject([
            'Authorization' => 'Bearer token',
            'TraceParent' => 'old',
            'TRACESTATE' => 'old',
        ], $context);

        self::assertSame([
            'Authorization' => 'Bearer token',
            'traceparent' => '00-' . self::TRACE_ID . '-' . self::SPAN_ID . '-01',
            'tracestate' => 'rojo=1',
        ], $headers);

        $withoutState = $propagator->inject(['tracestate' => 'old'], new SpanContext(self::TRACE_ID, self::SPAN_ID));
        self::assertSame([
            'traceparent' => '00-' . self::TRACE_ID . '-' . self::SPAN_ID . '-00',
        ], $withoutState);
    }

    #[Test]
    public function traceStateCacheAndCharacterRulesStayConsistent(): void
    {
        self::assertSame('a=b c', TraceContext::parseTraceState('a=b c'));
        self::assertNull(TraceContext::parseTraceState("a=b\tc"));
        self::assertNull(TraceContext::parseTraceState('a= b='));
        self::assertNull(TraceContext::parseTraceState(str_repeat('a', 257) . '=1'));
        self::assertSame(str_repeat('a', 256) . '=1', TraceContext::parseTraceState(str_repeat('a', 256) . '=1'));
        self::assertSame('a@b=1', TraceContext::parseTraceState('a@b=1'));
        self::assertNull(TraceContext::parseTraceState('a@' . str_repeat('b', 15) . '=1'));

        self::assertNull(TraceContext::parseTraceState('bad'));
        self::assertSame('rojo=1', TraceContext::parseTraceState('rojo=1'));
        self::assertNull(TraceContext::parseTraceState('bad'));
    }
}
