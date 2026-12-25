<?php

declare(strict_types=1);

namespace GardenManager\Platform\Temporal\Trace;

use Temporal\Worker\Transport\HostConnectionInterface;
use Temporal\Worker\Transport\RoadRunner;
use Temporal\WorkerFactory;

/**
 * Runs the tasks of RoadRunner over a connection that ends each with the export of its telemetry. A listener of the loop
 * cannot do that: the SDK runs the loop again within a task, in the middle of a workflow.
 */
final class TracedWorkerFactory extends WorkerFactory
{
    public function run(?HostConnectionInterface $host = null): int
    {
        return parent::run(new FlushingConnection($host ?? RoadRunner::create()));
    }
}
