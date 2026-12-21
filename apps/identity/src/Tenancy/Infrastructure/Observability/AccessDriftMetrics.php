<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Observability;

use OpenTelemetry\API\Metrics\GaugeInterface;
use OpenTelemetry\API\Metrics\MeterProviderInterface;

/**
 * The gauge of the reconcile: the tuples it found missing, which it wrote, and surplus, which it deleted.
 */
final readonly class AccessDriftMetrics
{
    public const string DRIFT = 'authz.reconcile.drift';
    public const string MISSING = 'missing';
    public const string SURPLUS = 'surplus';

    private GaugeInterface $drift;

    public function __construct(MeterProviderInterface $meters)
    {
        $this->drift = $meters->getMeter('garden-manager/identity-reconcile')
            ->createGauge(self::DRIFT, '{tuple}', 'Authorization tuples of identity that the last reconcile found missing or surplus in OpenFGA, by kind');
    }

    public function record(int $missing, int $surplus): void
    {
        $this->drift->record($missing, ['kind' => self::MISSING]);
        $this->drift->record($surplus, ['kind' => self::SURPLUS]);
    }
}
