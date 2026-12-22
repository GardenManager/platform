<?php

declare(strict_types=1);

namespace GardenManager\Platform\Observability\OpenTelemetry;

use OpenTelemetry\SDK\Metrics\AggregationTemporalitySelectorInterface;
use OpenTelemetry\SDK\Metrics\MetricExporterInterface;
use OpenTelemetry\SDK\Metrics\MetricMetadataInterface;
use OpenTelemetry\SDK\Metrics\PushMetricExporterInterface;
use OpenTelemetry\SDK\Metrics\TemporalityPreference;

/**
 * Asks for the counters and histograms of the exporter it wraps as deltas, what each recorded since its last export:
 * the threads of a request worker share one series, in which the Collector adds them up. An up-down counter stays
 * cumulative.
 */
final readonly class DeltaMetricExporter implements PushMetricExporterInterface, AggregationTemporalitySelectorInterface
{
    private TemporalityPreference $temporality;

    public function __construct(private MetricExporterInterface $exporter)
    {
        $this->temporality = TemporalityPreference::delta();
    }

    public function temporality(MetricMetadataInterface $metric): string
    {
        return $this->temporality->temporality($metric);
    }

    public function export(iterable $batch): bool
    {
        return $this->exporter->export($batch);
    }

    public function forceFlush(): bool
    {
        return !$this->exporter instanceof PushMetricExporterInterface || $this->exporter->forceFlush();
    }

    public function shutdown(): bool
    {
        return $this->exporter->shutdown();
    }
}
