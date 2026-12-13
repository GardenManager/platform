<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\Enum;

/**
 * What a membership makes its user in the tenant. The owner is the user who created the tenant.
 */
enum MembershipRole: string
{
    case Owner = 'owner';
}
