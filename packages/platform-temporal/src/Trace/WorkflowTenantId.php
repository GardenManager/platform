<?php

declare(strict_types=1);

namespace GardenManager\Platform\Temporal\Trace;

use GardenManager\Platform\Observability\Log\TenantIdSource;

/**
 * In the code of a workflow, which enters no tenant, the tenant it was started for; elsewhere that of the source it
 * decorates.
 */
final readonly class WorkflowTenantId implements TenantIdSource
{
    public function __construct(
        private TenantIdSource $source,
        private WorkflowRuns $runs,
    ) {}

    public function tenantId(): ?string
    {
        return $this->source->tenantId() ?? $this->runs->current()?->tenantId;
    }
}
