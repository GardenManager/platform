<?php

declare(strict_types=1);

namespace GardenManager\Platform\Observability\Testing;

use GardenManager\Platform\Observability\OpenTelemetry\Telemetry;
use OpenTelemetry\API\Instrumentation\Configurator;
use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\Context\ScopeInterface;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;

/**
 * Records spans in memory for a test, with the tracer provider of Telemetry: the spans of a request show up once the
 * kernel has terminated it, as they reach the Collector in a worker. The qa container disables the SDK of the
 * environment, so that without a recorder nothing is traced.
 */
final readonly class RecordedSpans
{
    private function __construct(
        private InMemoryExporter $exporter,
        private ScopeInterface $scope,
    ) {}

    public static function start(): self
    {
        $exporter = new InMemoryExporter();
        $scope = Configurator::create()
            ->withTracerProvider(Telemetry::tracerProvider($exporter))
            ->withPropagator(TraceContextPropagator::getInstance())
            ->activate();

        return new self($exporter, $scope);
    }

    public function stop(): void
    {
        $this->scope->detach();
    }

    /**
     * @return list<SpanDataInterface>
     */
    public function spans(): array
    {
        $spans = [];
        foreach ($this->exporter->getSpans() as $span) {
            if ($span instanceof SpanDataInterface) {
                $spans[] = $span;
            }
        }

        return $spans;
    }

    /**
     * Forgets the spans recorded so far.
     */
    public function clear(): void
    {
        $this->exporter->getStorage()->exchangeArray([]);
    }

    /**
     * Everything a span carries, as one string to search for what must never be in it.
     */
    public function dump(): string
    {
        $lines = [];
        foreach ($this->spans() as $span) {
            $lines[] = $span->getName();
            $lines[] = (string) json_encode($span->getAttributes()->toArray());
            foreach ($span->getEvents() as $event) {
                $lines[] = $event->getName() . ' ' . json_encode($event->getAttributes()->toArray());
            }
            $lines[] = $span->getStatus()->getDescription();
            $lines[] = (string) json_encode($span->getResource()->getAttributes()->toArray());
        }

        return implode("\n", $lines);
    }
}
