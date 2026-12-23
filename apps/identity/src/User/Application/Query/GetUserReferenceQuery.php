<?php

declare(strict_types=1);

namespace GardenManager\Identity\User\Application\Query;

use GardenManager\Identity\User\Application\View\UserReferenceView;
use GardenManager\Identity\User\Domain\Exception\UserNotFound;
use GardenManager\Platform\Cqrs\Attribute\NoPermissionRequired;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Query;
use Symfony\Component\Uid\Uuid;

/**
 * A user whom a command of identity names, by the user record that the login hook created, without its personal data.
 *
 * @implements Query<UserReferenceView>
 */
#[NoPermissionRequired(reason: 'It tells only that a principal signed in once, which a command that names a user needs, and returns no personal data.')]
final readonly class GetUserReferenceQuery implements Query
{
    /** What an operation that asks this query declares. */
    public const array PROBLEMS = [UserNotFound::class];

    public function __construct(
        public Principal $principal,
        public Uuid $userId,
    ) {}
}
