<?php

declare(strict_types=1);

namespace GardenManager\Platform\Observability\Tests\Unit\Trace;

use GardenManager\Platform\Observability\Trace\CurrentSpanTraceContext;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanContext;
use OpenTelemetry\API\Trace\TraceFlags;
use OpenTelemetry\API\Trace\TraceState;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(CurrentSpanTraceContext::class)]
final class CurrentSpanTraceContextTest extends TestCase
{
    private const string TRACE_ID = '4bf92f3577b34da6a3ce929d0e0e4736';
    private const string SPAN_ID = '00f067aa0ba902b7';

    public function testIsTheContextOfTheCurrentSpan(): void
    {
        $context = SpanContext::create(self::TRACE_ID, self::SPAN_ID, TraceFlags::SAMPLED, new TraceState('vendor=value'));
        $scope = Span::wrap($context)->activate();

        try {
            $traceContext = new CurrentSpanTraceContext();
            $traceParent = $traceContext->traceParent();

            self::assertNotNull($traceParent);
            self::assertSame('00-' . self::TRACE_ID . '-' . self::SPAN_ID . '-01', $traceParent->toHeader());
            self::assertSame('vendor=value', $traceContext->traceState());
        } finally {
            $scope->detach();
        }
    }

    public function testAnUnsampledSpanStillNamesItsTrace(): void
    {
        $scope = Span::wrap(SpanContext::create(self::TRACE_ID, self::SPAN_ID))->activate();

        try {
            $traceParent = new CurrentSpanTraceContext()->traceParent();

            self::assertNotNull($traceParent);
            self::assertFalse($traceParent->isSampled());
        } finally {
            $scope->detach();
        }
    }

    public function testThereIsNoneWithoutASpan(): void
    {
        $traceContext = new CurrentSpanTraceContext();

        self::assertNull($traceContext->traceParent());
        self::assertNull($traceContext->traceState());
    }
}
