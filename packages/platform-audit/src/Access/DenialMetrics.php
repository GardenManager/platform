<?php

declare(strict_types=1);

namespace GardenManager\Platform\Audit\Access;

use OpenTelemetry\API\Metrics\CounterInterface;
use OpenTelemetry\API\Metrics\MeterProviderInterface;

/**
 * The denied requests of the tenants by what became of them: recorded in the audit log, suppressed beyond the limit of
 * a principal in a tenant, or failed to record.
 */
final readonly class DenialMetrics
{
    public const string DENIALS = 'audit.denials';
    public const string RECORDED = 'recorded';
    public const string SUPPRESSED = 'suppressed';
    public const string FAILED = 'failed';

    private CounterInterface $denials;

    public function __construct(MeterProviderInterface $meters)
    {
        $this->denials = $meters->getMeter('garden-manager/audit')
            ->createCounter(self::DENIALS, '{request}', 'Denied requests of the tenants, by whether the audit log recorded them');
    }

    /**
     * @param self::RECORDED|self::SUPPRESSED|self::FAILED $outcome
     */
    public function denied(string $outcome): void
    {
        $this->denials->add(1, ['outcome' => $outcome]);
    }
}
