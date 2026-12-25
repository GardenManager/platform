<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Workflow;

use GardenManager\Identity\Tenancy\Application\TenantProvisioning;
use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use GardenManager\Platform\Temporal\Start\WorkflowStarts;
use Symfony\Component\Uid\UuidV5;

/**
 * Starts TenantProvisioningWorkflow under the id of the tenant, and each further run under an id of its own besides,
 * since a workflow id runs once.
 */
final readonly class WorkflowTenantProvisioning implements TenantProvisioning
{
    public function __construct(
        private WorkflowStarts $workflows,
    ) {}

    public function start(Tenant $tenant): void
    {
        $this->enqueue($tenant, (string) $tenant->tenantId());
    }

    public function restart(Tenant $tenant): void
    {
        $this->enqueue($tenant, $tenant->tenantId() . '/' . $tenant->provisioningRun());
    }

    private function enqueue(Tenant $tenant, string $run): void
    {
        $this->workflows->enqueue(
            $tenant->tenantId(),
            TenantProvisioningWorkflow::NAME,
            TenantProvisioningWorkflow::NAME . '/' . $run,
            $tenant->tenantId(),
            new UuidV5($tenant->founderId()->toRfc4122()),
            $tenant->provisioningRun(),
        );
    }
}
