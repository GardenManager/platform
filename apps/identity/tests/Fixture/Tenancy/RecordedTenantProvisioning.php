<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Fixture\Tenancy;

use GardenManager\Identity\Tenancy\Application\TenantProvisioning;
use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;

/**
 * The tenants whose provisioning a handler started, by their ids.
 */
final class RecordedTenantProvisioning implements TenantProvisioning
{
    /** @var list<array{string, string}> */
    private array $recorded = [];

    public function start(Tenant $tenant): void
    {
        $this->recorded[] = ['start', (string) $tenant->tenantId()];
    }

    public function restart(Tenant $tenant): void
    {
        $this->recorded[] = ['restart', (string) $tenant->tenantId()];
    }

    /**
     * @return list<array{string, string}>
     */
    public function recorded(): array
    {
        return $this->recorded;
    }
}
