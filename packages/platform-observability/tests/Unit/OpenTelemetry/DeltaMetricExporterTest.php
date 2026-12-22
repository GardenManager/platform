<?php

declare(strict_types=1);

namespace GardenManager\Platform\Observability\Tests\Unit\OpenTelemetry;

use GardenManager\Platform\Observability\OpenTelemetry\DeltaMetricExporter;
use GardenManager\Platform\Observability\OpenTelemetry\Telemetry;
use OpenTelemetry\SDK\Metrics\Data\Histogram;
use OpenTelemetry\SDK\Metrics\Data\Sum;
use OpenTelemetry\SDK\Metrics\Data\Temporality;
use OpenTelemetry\SDK\Metrics\InstrumentType;
use OpenTelemetry\SDK\Metrics\MetricExporter\InMemoryExporter;
use OpenTelemetry\SDK\Metrics\MetricMetadataInterface;
use OpenTelemetry\SDK\Metrics\TemporalityPreference;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(DeltaMetricExporter::class)]
final class DeltaMetricExporterTest extends TestCase
{
    private const string DISABLED = 'OTEL_SDK_DISABLED';

    private string|false $disabled = false;

    protected function setUp(): void
    {
        $this->disabled = getenv(self::DISABLED);
        putenv(self::DISABLED . '=false');
    }

    protected function tearDown(): void
    {
        putenv(false === $this->disabled ? self::DISABLED : self::DISABLED . '=' . $this->disabled);
    }

    public function testTheExportsOfTwoThreadsAddUpToWhatBothRecorded(): void
    {
        $series = new InMemoryExporter(temporality: TemporalityPreference::cumulative());
        $threads = [
            Telemetry::meterProvider(new DeltaMetricExporter($series)),
            Telemetry::meterProvider(new DeltaMetricExporter($series)),
        ];
        $counters = [];
        $histograms = [];
        foreach ($threads as $thread) {
            $counters[] = $thread->getMeter('test')->createCounter('work.done');
            $histograms[] = $thread->getMeter('test')->createHistogram('work.duration', 's');
        }

        foreach ([0, 1, 0, 0, 1] as $request => $thread) {
            $counters[$thread]->add($request + 1);
            $histograms[$thread]->record(0.5);
            $threads[$thread]->forceFlush();
        }

        $done = [];
        $durations = 0;
        foreach ($series->collect() as $metric) {
            if ($metric->data instanceof Sum) {
                self::assertSame(Temporality::DELTA, $metric->data->temporality);
                foreach ($metric->data->dataPoints as $point) {
                    $done[] = $point->value;
                }
            }
            if ($metric->data instanceof Histogram) {
                self::assertSame(Temporality::DELTA, $metric->data->temporality);
                foreach ($metric->data->dataPoints as $point) {
                    $durations += $point->count;
                }
            }
        }
        self::assertSame([1, 2, 3, 4, 5], $done);
        self::assertSame(5, $durations);
    }

    #[DataProvider('instruments')]
    public function testItAsksForDeltasOfWhatAddsUp(string $instrument, string $temporality): void
    {
        $metric = self::createStub(MetricMetadataInterface::class);
        $metric->method('instrumentType')->willReturn($instrument);

        self::assertSame($temporality, new DeltaMetricExporter(new InMemoryExporter())->temporality($metric));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function instruments(): iterable
    {
        yield 'a counter' => [InstrumentType::COUNTER, Temporality::DELTA];
        yield 'a histogram' => [InstrumentType::HISTOGRAM, Temporality::DELTA];
        yield 'an up-down counter' => [InstrumentType::UP_DOWN_COUNTER, Temporality::CUMULATIVE];
    }

    public function testItShutsTheWrappedExporterDown(): void
    {
        $exporter = new InMemoryExporter();
        $delta = new DeltaMetricExporter($exporter);
        self::assertTrue($delta->forceFlush());

        self::assertTrue($delta->shutdown());

        self::assertFalse($exporter->export([]));
    }
}
