<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\Persistence;

use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use GardenManager\Identity\Tenancy\Domain\ValueObject\AccessibleTenant;
use GardenManager\Platform\Tenancy\Attribute\CrossTenant;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * The tenants. Row-level security shows a tenant inside its own tenant transaction, and outside any tenant to the
 * users with a membership in it and to the admins of its organization.
 */
interface TenantRepository
{
    public function add(Tenant $tenant): void;

    public function remove(Tenant $tenant): void;

    public function find(Ulid $tenantId): ?Tenant;

    /**
     * The tenant, its row locked for share until the transaction ends.
     */
    public function findForShare(Ulid $tenantId): ?Tenant;

    /**
     * The tenant, its row locked for update until the transaction ends, so that its roles are named one command at a
     * time.
     */
    public function findForUpdate(Ulid $tenantId): ?Tenant;

    /**
     * The first $limit tenants that the user reaches, through a membership or as an admin of their organization, in
     * ascending order of their ids after $after, or from the first.
     *
     * @return list<AccessibleTenant>
     */
    #[CrossTenant(reason: 'The tenants of a user span tenants; outside a tenant row-level security shows only those that the principal reaches.')]
    public function accessibleAfter(Uuid $userId, ?Ulid $after, int $limit): array;

    /**
     * The last $limit tenants that the user reaches before $before, in descending order of their ids.
     *
     * @return list<AccessibleTenant>
     */
    #[CrossTenant(reason: 'The tenants of a user span tenants; outside a tenant row-level security shows only those that the principal reaches.')]
    public function accessibleBefore(Uuid $userId, Ulid $before, int $limit): array;
}
