<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Application\View;

/**
 * A role that a member holds: assigned to the member itself, or to the group.
 */
final readonly class HeldRole
{
    public function __construct(
        public AssignedRole $role,
        public ?AssignedGroup $group,
    ) {}
}
