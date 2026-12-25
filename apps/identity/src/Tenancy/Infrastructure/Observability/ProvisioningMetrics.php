<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Observability;

use DateTimeImmutable;
use GardenManager\Identity\Tenancy\Infrastructure\Persistence\SystemProvisioningBacklog;
use GardenManager\Platform\Temporal\Metrics\ReportedMetrics;
use OpenTelemetry\API\Metrics\GaugeInterface;
use OpenTelemetry\API\Metrics\MeterProviderInterface;

/**
 * The gauges of the tenants that wait for their provisioning or failed it, which the starter reports from the rows, so
 * that a worker that is down and a run that was lost show too.
 */
final readonly class ProvisioningMetrics implements ReportedMetrics
{
    public const string AGE = 'tenant.provisioning.age';
    public const string FAILED = 'tenant.provisioning.failed';

    private GaugeInterface $age;
    private GaugeInterface $failed;

    public function __construct(
        MeterProviderInterface $meters,
        private SystemProvisioningBacklog $backlog,
    ) {
        $meter = $meters->getMeter('garden-manager/identity-provisioning');
        $this->age = $meter->createGauge(self::AGE, 's', 'How long the tenant whose run began first has been provisioning');
        $this->failed = $meter->createGauge(self::FAILED, '{tenant}', 'Tenants whose provisioning failed');
    }

    public function record(DateTimeImmutable $now): void
    {
        ['provisioningSince' => $since, 'failed' => $failed] = $this->backlog->read();
        $this->age->record(null === $since ? 0 : max(0, $now->getTimestamp() - $since->getTimestamp()));
        $this->failed->record($failed);
    }
}
