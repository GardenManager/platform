<?php

declare(strict_types=1);

namespace GardenManager\Platform\Observability\OpenTelemetry;

use OpenTelemetry\SDK\Common\Future\CancellationInterface;
use OpenTelemetry\SDK\Common\Future\FutureInterface;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use OpenTelemetry\SDK\Trace\SpanExporterInterface;

/**
 * Exports of every exception on a span its class only: a message, which a stack trace repeats, may hold the values of a
 * database row or a URL. The log line of the failure, which names the same trace, has the rest.
 */
final readonly class ExceptionTypesOnly implements SpanExporterInterface
{
    public function __construct(private SpanExporterInterface $exporter) {}

    /**
     * @param iterable<SpanDataInterface> $batch
     */
    public function export(iterable $batch, ?CancellationInterface $cancellation = null): FutureInterface
    {
        $spans = [];
        foreach ($batch as $span) {
            $spans[] = [] === $span->getEvents() ? $span : new SpanWithExceptionTypes($span);
        }

        return $this->exporter->export($spans, $cancellation);
    }

    public function shutdown(?CancellationInterface $cancellation = null): bool
    {
        return $this->exporter->shutdown($cancellation);
    }

    public function forceFlush(?CancellationInterface $cancellation = null): bool
    {
        return $this->exporter->forceFlush($cancellation);
    }
}
