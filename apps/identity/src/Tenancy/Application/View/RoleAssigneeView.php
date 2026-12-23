<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\View;

use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * A member or a group that a role is assigned to: a member by the principal id, with the name and the email of the user
 * record, a group by its id and its name.
 */
final readonly class RoleAssigneeView
{
    public function __construct(
        public ?Uuid $userId,
        public ?Ulid $groupId,
        public ?string $name,
        public ?string $email,
    ) {}
}
