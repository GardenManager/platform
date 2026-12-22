<?php

declare(strict_types=1);

namespace GardenManager\Platform\Observability\Testing;

use GardenManager\Platform\Observability\OpenTelemetry\DeltaMetricExporter;
use GardenManager\Platform\Observability\OpenTelemetry\Telemetry;
use OpenTelemetry\API\Instrumentation\Configurator;
use OpenTelemetry\Context\ScopeInterface;
use OpenTelemetry\SDK\Metrics\Data\Gauge;
use OpenTelemetry\SDK\Metrics\Data\Sum;
use OpenTelemetry\SDK\Metrics\MeterProviderInterface;
use OpenTelemetry\SDK\Metrics\MetricExporter\InMemoryExporter;
use OpenTelemetry\SDK\Metrics\MetricExporterInterface;
use OpenTelemetry\SDK\Metrics\TemporalityPreference;

/**
 * Records metrics in memory for a test, with the meter provider of Telemetry: a metric shows up once the code under
 * test flushes, as it reaches the Collector in a long-running command, or at the end of a request. A meter provider
 * hands out no-op meters while OTEL_SDK_DISABLED is set, as in the qa container, so the recording turns the SDK on
 * until stop().
 */
final readonly class RecordedMetrics
{
    private const string DISABLED = 'OTEL_SDK_DISABLED';

    private function __construct(
        private InMemoryExporter $exporter,
        private MeterProviderInterface $provider,
        private ScopeInterface $scope,
        private string|false $disabled,
    ) {}

    /**
     * Records cumulative sums, as a console command exports them by default.
     */
    public static function start(): self
    {
        $exporter = new InMemoryExporter(temporality: TemporalityPreference::cumulative());

        return self::record($exporter, $exporter);
    }

    /**
     * Records deltas, as a worker that serves requests exports them.
     */
    public static function startInRequestWorker(): self
    {
        $exporter = new InMemoryExporter();

        return self::record($exporter, new DeltaMetricExporter($exporter));
    }

    private static function record(InMemoryExporter $exporter, MetricExporterInterface $exportedTo): self
    {
        $disabled = getenv(self::DISABLED);
        putenv(self::DISABLED . '=false');
        $provider = Telemetry::meterProvider($exportedTo);
        $scope = Configurator::create()->withMeterProvider($provider)->activate();

        return new self($exporter, $provider, $scope, $disabled);
    }

    public function stop(): void
    {
        $this->scope->detach();
        $this->provider->shutdown();
        putenv(false === $this->disabled ? self::DISABLED : self::DISABLED . '=' . $this->disabled);
    }

    /**
     * The values of the metric $name in the order they were exported.
     *
     * @return list<float|int>
     */
    public function values(string $name): array
    {
        $values = [];
        foreach ($this->exporter->collect() as $metric) {
            if ($metric->name !== $name || !($metric->data instanceof Gauge || $metric->data instanceof Sum)) {
                continue;
            }
            foreach ($metric->data->dataPoints as $point) {
                $values[] = $point->value;
            }
        }

        return $values;
    }

    /**
     * The data points of the last export of the metric $name, with their attributes.
     *
     * @return list<array{value: float|int, attributes: array<array-key, mixed>}>
     */
    public function points(string $name): array
    {
        $points = [];
        foreach ($this->exporter->collect() as $metric) {
            if ($metric->name !== $name || !($metric->data instanceof Gauge || $metric->data instanceof Sum)) {
                continue;
            }
            $points = [];
            foreach ($metric->data->dataPoints as $point) {
                $points[] = ['value' => $point->value, 'attributes' => $point->attributes->toArray()];
            }
        }

        return $points;
    }

    /**
     * The last exported value of the metric $name, or null when it was never exported.
     */
    public function last(string $name): float|int|null
    {
        $values = $this->values($name);

        return [] === $values ? null : array_last($values);
    }
}
