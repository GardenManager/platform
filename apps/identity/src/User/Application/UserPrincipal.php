<?php

declare(strict_types=1);

namespace GardenManager\Identity\User\Application;

use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Authorization\PrincipalType;
use GardenManager\Platform\Cqrs\Exception\NotAUser;
use Symfony\Component\Uid\Uuid;

final class UserPrincipal
{
    /**
     * The principal id of a user principal.
     *
     * @throws NotAUser for a service principal
     */
    public static function idOf(Principal $principal): Uuid
    {
        if (PrincipalType::User !== $principal->type) {
            throw NotAUser::principal($principal);
        }

        return Uuid::fromString($principal->id);
    }
}
