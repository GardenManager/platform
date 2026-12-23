<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\Enum;

/**
 * Who keeps a member in a group: whoever manages the groups, or the group claim of the member's access tokens.
 */
enum GroupMemberOrigin: string
{
    case Manual = 'manual';
    case Claim = 'claim';
}
