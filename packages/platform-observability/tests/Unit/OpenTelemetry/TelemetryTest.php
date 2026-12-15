<?php

declare(strict_types=1);

namespace GardenManager\Platform\Observability\Tests\Unit\OpenTelemetry;

use GardenManager\Platform\Observability\OpenTelemetry\Telemetry;
use GardenManager\Platform\Observability\Testing\RecordedMetrics;
use InvalidArgumentException;
use OpenTelemetry\API\Common\Time\Clock;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Instrumentation\Configurator;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Contrib\Otlp\LogsExporter;
use OpenTelemetry\Contrib\Otlp\MetricExporter;
use OpenTelemetry\SDK\Logs\Exporter\InMemoryExporter as InMemoryLogExporter;
use OpenTelemetry\SDK\Logs\Exporter\NoopExporter;
use OpenTelemetry\SDK\Metrics\MetricExporter\NoopMetricExporter;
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

    public function testTheLogExporterIsOtlpByDefaultAndNoneWhenSwitchedOff(): void
    {
        self::assertInstanceOf(LogsExporter::class, Telemetry::logExporter());

        $_SERVER['OTEL_LOGS_EXPORTER'] = 'none';
        try {
            self::assertInstanceOf(NoopExporter::class, Telemetry::logExporter());
        } finally {
            unset($_SERVER['OTEL_LOGS_EXPORTER']);
        }
    }

    public function testAnotherLogExporterIsRefused(): void
    {
        $_SERVER['OTEL_LOGS_EXPORTER'] = 'console';
        try {
            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessageIsOrContains('OTEL_LOGS_EXPORTER is "console"; it must be otlp or none.');

            Telemetry::logExporter();
        } finally {
            unset($_SERVER['OTEL_LOGS_EXPORTER']);
        }
    }

    public function testAFlushExportsTheSpansLogRecordsAndMetricsRecordedSoFar(): void
    {
        $spans = new InMemoryExporter();
        $logs = new InMemoryLogExporter();
        $metrics = RecordedMetrics::start();
        $caller = Configurator::create()
            ->withTracerProvider(Telemetry::tracerProvider($spans))
            ->withLoggerProvider(Telemetry::loggerProvider($logs))
            ->activate();

        try {
            Globals::tracerProvider()->getTracer('test')->spanBuilder('work')->startSpan()->end();
            Globals::loggerProvider()->getLogger('test')->logRecordBuilder()->setBody('worked')->emit();
            Globals::meterProvider()->getMeter('test')->createGauge('work.backlog')->record(3);
            self::assertCount(0, $spans->getSpans());
            self::assertCount(0, $logs->getStorage());
            self::assertSame([], $metrics->values('work.backlog'));

            Telemetry::flush();

            self::assertCount(1, $spans->getSpans());
            self::assertCount(1, $logs->getStorage());
            self::assertSame([3], $metrics->values('work.backlog'));
        } finally {
            $caller->detach();
            $metrics->stop();
        }
    }

    public function testTheMetricExporterIsOtlpByDefaultAndNoneWhenSwitchedOff(): void
    {
        self::assertInstanceOf(MetricExporter::class, Telemetry::metricExporter());

        $_SERVER['OTEL_METRICS_EXPORTER'] = 'none';
        try {
            self::assertInstanceOf(NoopMetricExporter::class, Telemetry::metricExporter());
        } finally {
            unset($_SERVER['OTEL_METRICS_EXPORTER']);
        }
    }

    public function testAnotherMetricExporterIsRefused(): void
    {
        $_SERVER['OTEL_METRICS_EXPORTER'] = 'prometheus';
        try {
            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessageIsOrContains('OTEL_METRICS_EXPORTER is "prometheus"; it must be otlp or none.');

            Telemetry::metricExporter();
        } finally {
            unset($_SERVER['OTEL_METRICS_EXPORTER']);
        }
    }
}
