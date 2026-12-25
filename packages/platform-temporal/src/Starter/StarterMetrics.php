<?php

declare(strict_types=1);

namespace GardenManager\Platform\Temporal\Starter;

use DateTimeImmutable;
use GardenManager\Platform\Messaging\Relay\Backlog;
use OpenTelemetry\API\Metrics\GaugeInterface;
use OpenTelemetry\API\Metrics\MeterProviderInterface;

/**
 * The gauges of a starter: the age of the oldest workflow that is not started, their number, and whether the starter
 * leads.
 */
final readonly class StarterMetrics
{
    public const string LAG = 'workflow_start.lag';
    public const string PENDING = 'workflow_start.pending';
    public const string LEADER = 'workflow_start.leader';

    private GaugeInterface $lag;
    private GaugeInterface $pending;
    private GaugeInterface $leader;

    public function __construct(MeterProviderInterface $meters)
    {
        $meter = $meters->getMeter('garden-manager/workflow-starter');
        $this->lag = $meter->createGauge(self::LAG, 's', 'Age of the oldest workflow start that Temporal has not confirmed');
        $this->pending = $meter->createGauge(self::PENDING, '{workflow}', 'Workflow starts that Temporal has not confirmed');
        $this->leader = $meter->createGauge(self::LEADER, '1', 'Whether this starter is the leader that starts the workflows');
    }

    /**
     * Records the backlog, unless the database could not tell it, and the leader flag.
     */
    public function record(?Backlog $backlog, bool $leader, DateTimeImmutable $now): void
    {
        if (null !== $backlog) {
            $this->lag->record($backlog->lag($now));
            $this->pending->record($backlog->count);
        }
        $this->leader->record($leader ? 1 : 0);
    }
}
