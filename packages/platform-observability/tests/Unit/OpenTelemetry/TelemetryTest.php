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
use OpenTelemetry\SDK\Metrics\AggregationTemporalitySelectorInterface;
use OpenTelemetry\SDK\Metrics\Data\Temporality;
use OpenTelemetry\SDK\Metrics\InstrumentType;
use OpenTelemetry\SDK\Metrics\MetricExporter\NoopMetricExporter;
use OpenTelemetry\SDK\Metrics\MetricExporterInterface;
use OpenTelemetry\SDK\Metrics\MetricMetadataInterface;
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

    public function testTheEndOfARequestExportsWhatTheRequestAddedToItsMetrics(): void
    {
        $metrics = RecordedMetrics::startInRequestWorker();

        try {
            $counter = Globals::meterProvider()->getMeter('test')->createCounter('work.done');
            Telemetry::startRequest();
            $counter->add(3);
            self::assertSame([], $metrics->values('work.done'));
            Telemetry::endRequest();
            self::assertSame([3], $metrics->values('work.done'));

            Telemetry::startRequest();
            Telemetry::endRequest();
            Telemetry::startRequest();
            $counter->add(2);
            Telemetry::endRequest();

            self::assertSame([3, 2], $metrics->values('work.done'));
        } finally {
            $metrics->stop();
        }
    }

    public function testAWorkerThatServesRequestsExportsDeltasAndAConsoleCommandWhatTheEnvironmentNames(): void
    {
        $counter = self::createStub(MetricMetadataInterface::class);
        $counter->method('instrumentType')->willReturn(InstrumentType::COUNTER);

        self::assertSame(Temporality::DELTA, self::temporality(Telemetry::metricExporter('frankenphp'), $counter));
        self::assertSame(Temporality::CUMULATIVE, self::temporality(Telemetry::metricExporter('cli'), $counter));

        $_SERVER['OTEL_EXPORTER_OTLP_METRICS_TEMPORALITY_PREFERENCE'] = 'cumulative';
        try {
            self::assertSame(Temporality::DELTA, self::temporality(Telemetry::metricExporter('frankenphp'), $counter));
            $_SERVER['OTEL_EXPORTER_OTLP_METRICS_TEMPORALITY_PREFERENCE'] = 'delta';
            self::assertSame(Temporality::DELTA, self::temporality(Telemetry::metricExporter('cli'), $counter));
        } finally {
            unset($_SERVER['OTEL_EXPORTER_OTLP_METRICS_TEMPORALITY_PREFERENCE']);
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

    private static function temporality(MetricExporterInterface $exporter, MetricMetadataInterface $metric): mixed
    {
        self::assertInstanceOf(AggregationTemporalitySelectorInterface::class, $exporter);

        return $exporter->temporality($metric);
    }
}
