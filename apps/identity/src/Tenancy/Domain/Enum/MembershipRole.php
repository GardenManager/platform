<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\Enum;

/**
 * What a membership makes its user in the tenant. The owner is a user who created the tenant or became an owner of it;
 * a member holds no permission of the tenant beyond entering it, unless a role grants one.
 */
enum MembershipRole: string
{
    case Owner = 'owner';
    case Member = 'member';
}
