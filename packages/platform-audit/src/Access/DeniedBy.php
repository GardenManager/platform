<?php

declare(strict_types=1);

namespace GardenManager\Platform\Audit\Access;

/**
 * What denied a request of a tenant.
 */
enum DeniedBy: string
{
    case MembershipGate = 'membership-gate';
    case Permission = 'permission';
    case Voter = 'voter';
}
