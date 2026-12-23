<?php

declare(strict_types=1);

namespace GardenManager\Identity\User\Application\Query;

use GardenManager\Identity\User\Application\View\UserProfileView;
use GardenManager\Platform\Cqrs\Attribute\NoPermissionRequired;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Query;
use Symfony\Component\Uid\Uuid;

/**
 * The names and emails of users whom identity shows to someone else, such as the members of a tenant to who manages
 * them, in the order of their principal ids.
 *
 * @implements Query<list<UserProfileView>>
 */
#[NoPermissionRequired(reason: 'The message that shows the users to its principal decides whether they may see them.')]
final readonly class ListUserProfilesQuery implements Query
{
    /**
     * @param list<Uuid> $userIds
     */
    public function __construct(
        public Principal $principal,
        public array $userIds,
    ) {}
}
