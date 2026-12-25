<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Workflow;

use GardenManager\Identity\Tenancy\Application\TenantSuspension;
use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use GardenManager\Platform\Temporal\Start\WorkflowStarts;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV5;

/**
 * Starts TenantSuspensionWorkflow and TenantResumptionWorkflow, each under the ids of the tenant and of the run, since a
 * tenant is suspended more than once and a workflow id runs once.
 */
final readonly class WorkflowTenantSuspension implements TenantSuspension
{
    public function __construct(
        private WorkflowStarts $workflows,
    ) {}

    public function suspend(Tenant $tenant, Uuid $userId): void
    {
        $this->enqueue(TenantSuspensionWorkflow::NAME, $tenant, $userId);
    }

    public function resume(Tenant $tenant, Uuid $userId): void
    {
        $this->enqueue(TenantResumptionWorkflow::NAME, $tenant, $userId);
    }

    private function enqueue(string $type, Tenant $tenant, Uuid $userId): void
    {
        $this->workflows->enqueue(
            $tenant->tenantId(),
            $type,
            sprintf('%s/%s/%s', $type, $tenant->tenantId(), $tenant->workflowRun()),
            $tenant->tenantId(),
            new UuidV5($userId->toRfc4122()),
            $tenant->workflowRun(),
        );
    }
}
