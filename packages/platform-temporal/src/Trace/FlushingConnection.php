<?php

declare(strict_types=1);

namespace GardenManager\Platform\Temporal\Trace;

use GardenManager\Platform\Observability\OpenTelemetry\Telemetry;
use Temporal\Worker\Transport\CommandBatch;
use Temporal\Worker\Transport\HostConnectionInterface;
use Temporal\Workflow;
use Throwable;

/**
 * Exports the telemetry of a worker process once RoadRunner has the answer of a task, of a workflow or an activity, so
 * that no answer waits for the export.
 */
final readonly class FlushingConnection implements HostConnectionInterface
{
    public function __construct(private HostConnectionInterface $connection) {}

    public function waitBatch(): ?CommandBatch
    {
        return $this->connection->waitBatch();
    }

    public function send(string $frame): void
    {
        $this->connection->send($frame);
        self::endTask();
    }

    public function error(Throwable $error): void
    {
        $this->connection->error($error);
        self::endTask();
    }

    private static function endTask(): void
    {
        // The SDK leaves the workflow of the last answer as the current one, which a line of the export would name.
        Workflow::setCurrentContext(null); // @phpstan-ignore staticMethod.internal
        Telemetry::flushUnlessFailing();
    }
}
