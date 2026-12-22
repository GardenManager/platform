<?php

declare(strict_types=1);

namespace GardenManager\Identity\User\Application\Query;

use GardenManager\Identity\User\Application\View\UserNameView;
use GardenManager\Platform\Cqrs\Attribute\NoPermissionRequired;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Query;
use Symfony\Component\Uid\Uuid;

/**
 * The name of a user whom identity shows to someone else, such as the one who sent an invitation.
 *
 * @implements Query<UserNameView>
 */
#[NoPermissionRequired(reason: 'The message that shows the name to its principal decides whether they may see it.')]
final readonly class GetUserNameQuery implements Query
{
    public function __construct(
        public Principal $principal,
        public Uuid $userId,
    ) {}
}
