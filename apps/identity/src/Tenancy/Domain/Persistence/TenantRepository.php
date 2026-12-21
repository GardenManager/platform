<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\Persistence;

use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use GardenManager\Platform\Tenancy\Attribute\CrossTenant;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * The tenants. Row-level security shows a tenant inside its own tenant transaction, and outside any tenant to the
 * users with a membership in it.
 */
interface TenantRepository
{
    public function add(Tenant $tenant): void;

    public function find(Ulid $tenantId): ?Tenant;

    /**
     * The tenant, its row locked for share until the transaction ends.
     */
    public function findForShare(Ulid $tenantId): ?Tenant;

    /**
     * The first $limit tenants in which the user has a membership, in ascending order of their ids after $after, or
     * from the first.
     *
     * @return list<Tenant>
     */
    #[CrossTenant(reason: 'The tenants of a user span tenants; outside a tenant row-level security shows only those of the principal.')]
    public function ofMemberAfter(Uuid $userId, ?Ulid $after, int $limit): array;

    /**
     * The last $limit tenants in which the user has a membership before $before, in descending order of their ids.
     *
     * @return list<Tenant>
     */
    #[CrossTenant(reason: 'The tenants of a user span tenants; outside a tenant row-level security shows only those of the principal.')]
    public function ofMemberBefore(Uuid $userId, Ulid $before, int $limit): array;
}
