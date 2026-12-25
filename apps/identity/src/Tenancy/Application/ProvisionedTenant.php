<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application;

use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use GardenManager\Identity\Tenancy\Domain\Enum\TenantStatus;
use GardenManager\Identity\Tenancy\Domain\Exception\TenantNotProvisioning;
use GardenManager\Identity\Tenancy\Domain\Persistence\TenantRepository;
use Symfony\Component\Uid\Ulid;

/**
 * The tenant of a step of the provisioning, its row locked until the transaction ends, so that its steps, late attempts
 * of them included, run one at a time and only while the tenant is being provisioned by their own run.
 */
final readonly class ProvisionedTenant
{
    public function __construct(
        private TenantRepository $tenants,
    ) {}

    /**
     * @throws TenantNotProvisioning
     */
    public function lock(Ulid $tenantId, Ulid $run): Tenant
    {
        return $this->find($tenantId, $run) ?? throw TenantNotProvisioning::withId($tenantId);
    }

    /**
     * The tenant to undo a step of, or null when it is not being provisioned, or by another run: an active tenant and
     * the work of another run lose nothing.
     */
    public function find(Ulid $tenantId, Ulid $run): ?Tenant
    {
        $tenant = $this->tenants->findForUpdate($tenantId);

        return TenantStatus::Provisioning === $tenant?->status() && $tenant->isProvisionedBy($run) ? $tenant : null;
    }
}
