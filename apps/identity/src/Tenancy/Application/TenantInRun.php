<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application;

use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use GardenManager\Identity\Tenancy\Domain\Enum\TenantStatus;
use GardenManager\Identity\Tenancy\Domain\Exception\TenantNotInRun;
use GardenManager\Identity\Tenancy\Domain\Persistence\TenantRepository;
use Symfony\Component\Uid\Ulid;

/**
 * The tenant of a step that suspends, resumes or deletes it, its row locked until the transaction ends, so that its steps, late
 * attempts of them included, run one at a time and only while their own run is at work on it.
 */
final readonly class TenantInRun
{
    public function __construct(
        private TenantRepository $tenants,
    ) {}

    /**
     * @param TenantStatus $status the one that the run began with
     *
     * @throws TenantNotInRun
     */
    public function lock(Ulid $tenantId, Ulid $run, TenantStatus $status): Tenant
    {
        $tenant = $this->tenants->findForUpdate($tenantId);
        if ($status !== $tenant?->status() || !$tenant->isInRun($run) || null !== $tenant->runEndedAt()) {
            throw TenantNotInRun::of($tenantId, $run);
        }

        return $tenant;
    }
}
