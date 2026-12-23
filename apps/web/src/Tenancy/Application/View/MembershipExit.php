<?php

declare(strict_types=1);

namespace GardenManager\Web\Tenancy\Application\View;

/**
 * What leaving a tenant means for the signed-in user, or why they cannot leave it.
 */
enum MembershipExit: string
{
    case LosesTenant = 'loses-tenant';
    /** An admin of the organization, who opens the tenant without the membership too. */
    case KeepsTenant = 'keeps-tenant';
    /** The only owner, who has to stay. */
    case LastOwner = 'last-owner';
    /** An admin of the organization without a membership. */
    case NoMember = 'no-member';
}
