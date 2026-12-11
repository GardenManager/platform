<?php

declare(strict_types=1);

namespace GardenManager\Platform\Observability\Testing;

use GardenManager\Platform\Observability\OpenTelemetry\Telemetry;
use OpenTelemetry\API\Instrumentation\Configurator;
use OpenTelemetry\Context\ScopeInterface;
use OpenTelemetry\SDK\Logs\Exporter\InMemoryExporter;
use OpenTelemetry\SDK\Logs\ReadableLogRecord;

/**
 * Records in memory, for a test, the log records that the OTLP handler emits, with the logger provider of Telemetry:
 * the records of a request show up once the kernel has terminated it, as they reach the Collector in a worker.
 */
final readonly class RecordedLogs
{
    private function __construct(
        private InMemoryExporter $exporter,
        private ScopeInterface $scope,
    ) {}

    public static function start(): self
    {
        $exporter = new InMemoryExporter();
        $scope = Configurator::create()
            ->withLoggerProvider(Telemetry::loggerProvider($exporter))
            ->activate();

        return new self($exporter, $scope);
    }

    public function stop(): void
    {
        $this->scope->detach();
    }

    /**
     * @return list<ReadableLogRecord>
     */
    public function records(): array
    {
        $records = [];
        foreach ($this->exporter->getStorage() as $record) {
            if ($record instanceof ReadableLogRecord) {
                $records[] = $record;
            }
        }

        return $records;
    }

    public function clear(): void
    {
        $this->exporter->getStorage()->exchangeArray([]);
    }
}
