<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Infrastructure\Observability;

use GardenManager\Audit\AuditLog\Domain\ValueObject\PartitionCoverage;
use OpenTelemetry\API\Metrics\GaugeInterface;
use OpenTelemetry\API\Metrics\MeterProviderInterface;

/**
 * The gauges of the partition job: the months after the current one that have a partition of both audit logs without a gap, and
 * the first day of the newest month that has one of both.
 */
final readonly class AuditPartitionMetrics
{
    public const string AHEAD = 'audit.partitions.ahead';
    public const string NEWEST = 'audit.partitions.newest';

    private GaugeInterface $ahead;
    private GaugeInterface $newest;

    public function __construct(MeterProviderInterface $meters)
    {
        $meter = $meters->getMeter('garden-manager/audit-partitions');
        $this->ahead = $meter->createGauge(self::AHEAD, '{month}', 'Months after the current one that have a partition of both audit logs, without a gap');
        $this->newest = $meter->createGauge(self::NEWEST, 's', 'First day of the newest month that has a partition of both audit logs, in Unix time');
    }

    public function record(PartitionCoverage $coverage): void
    {
        $this->ahead->record($coverage->monthsAhead);
        if (null !== $coverage->newest) {
            $this->newest->record($coverage->newest->firstDay->getTimestamp());
        }
    }
}
