<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\Persistence;

use GardenManager\Identity\Tenancy\Domain\Entity\Membership;

/**
 * The memberships. Row-level security shows them inside their tenant, and outside any tenant to their own user.
 */
interface MembershipRepository
{
    public function add(Membership $membership): void;
}
