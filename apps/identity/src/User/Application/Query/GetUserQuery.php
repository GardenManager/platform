<?php

declare(strict_types=1);

namespace GardenManager\Identity\User\Application\Query;

use GardenManager\Identity\User\Application\View\UserView;
use GardenManager\Platform\Cqrs\Attribute\NoPermissionRequired;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Query;
use Symfony\Component\Uid\Uuid;

/**
 * The user record of a user whom a command of identity names.
 *
 * @implements Query<UserView>
 */
#[NoPermissionRequired(reason: 'Only the handlers of identity commands ask it, after the permission check of their command; no endpoint answers it.')]
final readonly class GetUserQuery implements Query
{
    public function __construct(
        public Principal $principal,
        public Uuid $userId,
    ) {}
}
