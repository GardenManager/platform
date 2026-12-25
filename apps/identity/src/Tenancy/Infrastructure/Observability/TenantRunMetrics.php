<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Observability;

use DateTimeImmutable;
use GardenManager\Identity\Tenancy\Infrastructure\Persistence\SystemRunBacklog;
use GardenManager\Identity\Tenancy\Infrastructure\Workflow\TenantDeletionWorkflow;
use GardenManager\Identity\Tenancy\Infrastructure\Workflow\TenantResumptionWorkflow;
use GardenManager\Identity\Tenancy\Infrastructure\Workflow\TenantSuspensionWorkflow;
use GardenManager\Platform\Temporal\Metrics\ReportedMetrics;
use GardenManager\Platform\Temporal\Trace\SpanAttribute;
use OpenTelemetry\API\Metrics\GaugeInterface;
use OpenTelemetry\API\Metrics\MeterProviderInterface;

/**
 * The gauge of the tenants whose suspension, resumption or deletion is still at work, by the type of the workflow, which the starter
 * reports from the rows, so that a worker that is down and a run that was lost show too.
 */
final readonly class TenantRunMetrics implements ReportedMetrics
{
    public const string AGE = 'tenant.run.age';

    private GaugeInterface $age;

    public function __construct(
        MeterProviderInterface $meters,
        private SystemRunBacklog $backlog,
    ) {
        $this->age = $meters->getMeter('garden-manager/identity-tenant-runs')->createGauge(self::AGE, 's', 'How long the run of the workflow that began first has been at work on its tenant');
    }

    public function record(DateTimeImmutable $now): void
    {
        ['suspension' => $suspension, 'resumption' => $resumption, 'deletion' => $deletion] = $this->backlog->read();
        foreach ([TenantSuspensionWorkflow::NAME => $suspension, TenantResumptionWorkflow::NAME => $resumption, TenantDeletionWorkflow::NAME => $deletion] as $workflow => $since) {
            $this->age->record(null === $since ? 0 : max(0, $now->getTimestamp() - $since->getTimestamp()), [SpanAttribute::WORKFLOW_TYPE => $workflow]);
        }
    }
}
