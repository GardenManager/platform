<?php

declare(strict_types=1);

namespace GardenManager\Platform\Audit\Read;

use OpenTelemetry\API\Metrics\CounterInterface;
use OpenTelemetry\API\Metrics\MeterProviderInterface;

/**
 * The standard reads by what became of them: delivered to Kafka, or dropped.
 */
final readonly class ReadMetrics
{
    public const string STANDARD_READS = 'audit.standard_reads';
    public const string DELIVERED = 'delivered';
    public const string DROPPED = 'dropped';

    private CounterInterface $reads;

    public function __construct(MeterProviderInterface $meters)
    {
        $this->reads = $meters->getMeter('garden-manager/audit')
            ->createCounter(self::STANDARD_READS, '{request}', 'Standard reads of the tenants, by whether Kafka confirmed their audit event');
    }

    /**
     * @param self::DELIVERED|self::DROPPED $outcome
     */
    public function standardRead(string $outcome): void
    {
        $this->reads->add(1, ['outcome' => $outcome]);
    }
}
