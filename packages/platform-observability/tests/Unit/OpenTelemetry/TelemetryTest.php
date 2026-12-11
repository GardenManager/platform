<?php

declare(strict_types=1);

namespace GardenManager\Platform\Observability\Tests\Unit\OpenTelemetry;

use GardenManager\Platform\Observability\OpenTelemetry\Telemetry;
use OpenTelemetry\API\Common\Time\Clock;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Instrumentation\Configurator;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\Context\Context;
use OpenTelemetry\SDK\Logs\Exporter\InMemoryExporter as InMemoryLogExporter;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\BatchSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use OpenTelemetry\SemConv\Attributes\UrlAttributes;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversClass(Telemetry::class)]
final class TelemetryTest extends TestCase
{
    public function testTheEndOfARequestExportsItsSpansAndDetachesWhatItLeftAttached(): void
    {
        $exporter = new InMemoryExporter();
        $tracerProvider = new TracerProvider(new BatchSpanProcessor($exporter, Clock::getDefault(), scheduledDelayMillis: 3_600_000));
        $caller = Configurator::create()->withTracerProvider($tracerProvider)->activate();

        try {
            Telemetry::startRequest();
            $span = $tracerProvider->getTracer('test')->spanBuilder('GET')->startSpan();
            Context::storage()->attach($span->storeInContext(Context::getCurrent()));
            $span->end();
            self::assertCount(0, $exporter->getSpans());

            Telemetry::endRequest();

            self::assertCount(1, $exporter->getSpans());
            self::assertFalse(Span::getCurrent()->getContext()->isValid());
            self::assertSame($tracerProvider, Globals::tracerProvider());
        } finally {
            $caller->detach();
        }
    }

    public function testANestedStartKeepsTheScopeOfTheOuterOne(): void
    {
        $tracerProvider = new TracerProvider();
        $caller = Configurator::create()->withTracerProvider($tracerProvider)->activate();

        try {
            Telemetry::startRequest();
            Context::storage()->attach(Context::getCurrent());
            Telemetry::startRequest();

            Telemetry::endRequest();

            self::assertSame($tracerProvider, Globals::tracerProvider());
        } finally {
            $caller->detach();
        }
    }

    public function testAnEndWithoutAStartDetachesNothing(): void
    {
        $tracerProvider = new TracerProvider();
        $caller = Configurator::create()->withTracerProvider($tracerProvider)->activate();

        try {
            Telemetry::endRequest();

            self::assertSame($tracerProvider, Globals::tracerProvider());
        } finally {
            $caller->detach();
        }
    }

    public function testAnOutermostHandleThatThrowsEndsTheRequest(): void
    {
        $exporter = new InMemoryExporter();
        $tracerProvider = new TracerProvider(new BatchSpanProcessor($exporter, Clock::getDefault(), scheduledDelayMillis: 3_600_000));
        $caller = Configurator::create()->withTracerProvider($tracerProvider)->activate();

        try {
            Telemetry::handleStarted();
            $span = $tracerProvider->getTracer('test')->spanBuilder('GET')->startSpan();
            Context::storage()->attach($span->storeInContext(Context::getCurrent()));
            $span->end();

            Telemetry::handleReturned(new RuntimeException('handling failed'));

            self::assertCount(1, $exporter->getSpans());
            self::assertFalse(Span::getCurrent()->getContext()->isValid());
            self::assertSame($tracerProvider, Globals::tracerProvider());
        } finally {
            $caller->detach();
        }
    }

    public function testANestedHandleThatThrowsLeavesTheOuterRequestGoing(): void
    {
        $exporter = new InMemoryExporter();
        $tracerProvider = new TracerProvider(new BatchSpanProcessor($exporter, Clock::getDefault(), scheduledDelayMillis: 3_600_000));
        $caller = Configurator::create()->withTracerProvider($tracerProvider)->activate();

        try {
            Telemetry::handleStarted();
            $span = $tracerProvider->getTracer('test')->spanBuilder('GET')->startSpan();
            Context::storage()->attach($span->storeInContext(Context::getCurrent()));
            Telemetry::handleStarted();

            Telemetry::handleReturned(new RuntimeException('a sub-request failed'));

            self::assertSame($span->getContext()->getSpanId(), Span::getCurrent()->getContext()->getSpanId());
            self::assertCount(0, $exporter->getSpans());

            $span->end();
            Telemetry::handleReturned(null);
            Telemetry::endRequest();

            self::assertCount(1, $exporter->getSpans());
            self::assertFalse(Span::getCurrent()->getContext()->isValid());
        } finally {
            $caller->detach();
        }
    }

    public function testTheTracerProviderSkipsHealthChecksAndExportsWhenFlushed(): void
    {
        $exporter = new InMemoryExporter();
        $tracerProvider = Telemetry::tracerProvider($exporter);
        $tracer = $tracerProvider->getTracer('test');

        $health = $tracer->spanBuilder('GET')->setSpanKind(SpanKind::KIND_SERVER)->setAttribute(UrlAttributes::URL_PATH, '/health/live')->startSpan();
        $other = $tracer->spanBuilder('GET')->setSpanKind(SpanKind::KIND_SERVER)->setAttribute(UrlAttributes::URL_PATH, '/')->startSpan();
        self::assertFalse($health->isRecording());
        self::assertTrue($other->isRecording());

        $health->end();
        $other->end();
        self::assertCount(0, $exporter->getSpans());
        $tracerProvider->forceFlush();
        self::assertCount(1, $exporter->getSpans());
    }

    public function testTheEndOfARequestExportsItsLogRecords(): void
    {
        $exporter = new InMemoryLogExporter();
        $loggerProvider = Telemetry::loggerProvider($exporter);
        $caller = Configurator::create()->withLoggerProvider($loggerProvider)->activate();

        try {
            Telemetry::startRequest();
            $loggerProvider->getLogger('test')->logRecordBuilder()->setBody('handled')->emit();
            self::assertCount(0, $exporter->getStorage());

            Telemetry::endRequest();

            self::assertCount(1, $exporter->getStorage());
        } finally {
            $caller->detach();
        }
    }
}
