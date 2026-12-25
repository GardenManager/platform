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
 * of them included, run one at a time and only while it is being provisioned.
 */
final readonly class ProvisionedTenant
{
    public function __construct(
        private TenantRepository $tenants,
    ) {}

    /**
     * @throws TenantNotProvisioning
     */
    public function lock(Ulid $tenantId): Tenant
    {
        return $this->find($tenantId) ?? throw TenantNotProvisioning::withId($tenantId);
    }

    /**
     * The tenant to undo a step of, or null when it is not being provisioned: an active tenant loses nothing.
     */
    public function find(Ulid $tenantId): ?Tenant
    {
        $tenant = $this->tenants->findForUpdate($tenantId);

        return TenantStatus::Provisioning === $tenant?->status() ? $tenant : null;
    }
}
