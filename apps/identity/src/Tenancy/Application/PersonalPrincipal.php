<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application;

use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Authorization\PrincipalType;
use LogicException;
use Symfony\Component\Uid\Uuid;

final class PersonalPrincipal
{
    /**
     * The principal id of a user, who can own a personal organization and be a member of tenants; a service can neither.
     */
    public static function idOf(Principal $principal): Uuid
    {
        if (PrincipalType::User !== $principal->type) {
            throw new LogicException(sprintf('%s is not a user and has no personal organization.', $principal));
        }

        return Uuid::fromString($principal->id);
    }
}
