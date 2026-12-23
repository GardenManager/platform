<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\View;

use GardenManager\Identity\Tenancy\Domain\Entity\RoleAssignment;
use Symfony\Component\Uid\Ulid;

/**
 * A role that a member holds: assigned to the member itself, or through the group that $groupId and $groupName name.
 */
final readonly class HeldRoleView
{
    public function __construct(
        public AssignedRoleView $role,
        public ?Ulid $groupId,
        public ?string $groupName,
    ) {}

    public static function of(RoleAssignment $assignment): self
    {
        return new self(AssignedRoleView::of($assignment->role()), $assignment->group()?->id(), $assignment->group()?->name());
    }
}
