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
     * The principal id of the user who owns a personal organization; a service has none.
     */
    public static function idOf(Principal $principal): Uuid
    {
        if (PrincipalType::User !== $principal->type) {
            throw new LogicException(sprintf('%s is not a user and has no personal organization.', $principal));
        }

        return Uuid::fromString($principal->id);
    }
}
