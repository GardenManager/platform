<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Relay;

use DateTimeImmutable;
use OpenTelemetry\API\Metrics\GaugeInterface;
use OpenTelemetry\API\Metrics\MeterProviderInterface;

/**
 * The gauges of a relay: the lag, the age of the oldest unpublished event, the number of unpublished events, and
 * whether the relay leads.
 */
final readonly class RelayMetrics
{
    public const string LAG = 'outbox.lag';
    public const string UNPUBLISHED = 'outbox.unpublished';
    public const string LEADER = 'outbox.leader';

    private GaugeInterface $lag;
    private GaugeInterface $unpublished;
    private GaugeInterface $leader;

    public function __construct(MeterProviderInterface $meters)
    {
        $meter = $meters->getMeter('garden-manager/outbox-relay');
        $this->lag = $meter->createGauge(self::LAG, 's', 'Age of the oldest unpublished outbox event');
        $this->unpublished = $meter->createGauge(self::UNPUBLISHED, '{event}', 'Unpublished outbox events');
        $this->leader = $meter->createGauge(self::LEADER, '1', 'Whether this relay is the leader that publishes');
    }

    /**
     * Records the backlog, unless the database could not tell it, and the leader flag.
     */
    public function record(?Backlog $backlog, bool $leader, DateTimeImmutable $now): void
    {
        if (null !== $backlog) {
            $this->lag->record($backlog->lag($now));
            $this->unpublished->record($backlog->count);
        }
        $this->leader->record($leader ? 1 : 0);
    }
}
