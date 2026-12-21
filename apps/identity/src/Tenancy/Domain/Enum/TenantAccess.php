<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\Enum;

/**
 * How a user reaches a tenant: through a membership of it, of any role, or only as an admin of its organization.
 */
enum TenantAccess: string
{
    case Member = 'member';
    case OrganizationAdmin = 'organization-admin';
}
