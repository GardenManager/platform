<?php

declare(strict_types=1);

namespace GardenManager\Identity\User\Application\Query;

use GardenManager\Identity\User\Application\View\UserView;
use GardenManager\Platform\Cqrs\Attribute\NoPermissionRequired;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Query;

/**
 * The user record of the principal.
 *
 * @implements Query<UserView>
 */
#[NoPermissionRequired(reason: 'A user reads only their own record, which the principal of the access token names.')]
final readonly class GetCurrentUserQuery implements Query
{
    public function __construct(
        public Principal $principal,
    ) {}
}
