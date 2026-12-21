<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\Persistence;

use GardenManager\Identity\Tenancy\Domain\Entity\Membership;
use Symfony\Component\Uid\Ulid;

/**
 * The memberships. Row-level security shows them inside their tenant, and outside any tenant to their own user.
 */
interface MembershipRepository
{
    public function add(Membership $membership): void;

    /**
     * The memberships of the tenant, their rows locked for share until the transaction ends, so that none is removed
     * or changed meanwhile.
     *
     * @return list<Membership>
     */
    public function ofTenantForShare(Ulid $tenantId): array;
}
