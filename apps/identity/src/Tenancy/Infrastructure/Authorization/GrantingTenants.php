<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Authorization;

use GardenManager\Identity\Tenancy\Domain\Persistence\TenantRepository;
use Symfony\Component\Uid\Ulid;

/**
 * Whether the rows of a tenant grant access: not once it is suspended, whose tuples a workflow then deletes.
 */
final readonly class GrantingTenants
{
    public function __construct(
        private TenantRepository $tenants,
    ) {}

    /**
     * Locks the row of the tenant for share until the transaction ends, so that a suspension waits until the tuples of
     * the caller are written.
     */
    public function has(Ulid $tenantId): bool
    {
        return $this->tenants->findForShare($tenantId)?->status()->grantsAccess() ?? false;
    }
}
