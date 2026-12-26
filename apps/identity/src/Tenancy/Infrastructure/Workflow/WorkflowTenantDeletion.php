<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Workflow;

use GardenManager\Identity\Tenancy\Application\TenantDeletion;
use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use GardenManager\Platform\Temporal\Start\WorkflowStarts;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV5;

/**
 * Starts TenantDeletionWorkflow under the ids of the tenant and of the run, since a deletion that failed or was lost may be
 * asked for again and a workflow id runs once.
 */
final readonly class WorkflowTenantDeletion implements TenantDeletion
{
    public function __construct(
        private WorkflowStarts $workflows,
    ) {}

    public function start(Tenant $tenant, Uuid $userId): void
    {
        $this->workflows->enqueue(
            $tenant->tenantId(),
            TenantDeletionWorkflow::NAME,
            sprintf('%s/%s/%s', TenantDeletionWorkflow::NAME, $tenant->tenantId(), $tenant->workflowRun()),
            $tenant->tenantId(),
            $tenant->organizationId(),
            new UuidV5($userId->toRfc4122()),
            $tenant->workflowRun(),
        );
    }
}
