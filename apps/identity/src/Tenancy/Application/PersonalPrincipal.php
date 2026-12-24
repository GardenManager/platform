<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application;

use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Authorization\PrincipalType;
use GardenManager\Platform\Cqrs\Exception\NotAUser;
use Symfony\Component\Uid\Uuid;

final class PersonalPrincipal
{
    /**
     * The principal id of a user, who can own a personal organization and be a member of tenants; a service can neither.
     *
     * @throws NotAUser for a service
     */
    public static function idOf(Principal $principal): Uuid
    {
        if (PrincipalType::User !== $principal->type) {
            throw NotAUser::principal($principal);
        }

        return Uuid::fromString($principal->id);
    }
}
