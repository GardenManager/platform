<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Application\View;

/**
 * A page of the members and groups that a role is assigned to, in the order they were assigned it, with how many there
 * are in all and the opaque cursors of the next and the previous page, null at the ends.
 */
final readonly class RoleAssignees
{
    /**
     * @param list<Member|AssignedGroup> $items
     */
    public function __construct(
        public array $items,
        public int $memberCount,
        public int $groupCount,
        public ?string $next = null,
        public ?string $previous = null,
    ) {}

    public function total(): int
    {
        return $this->memberCount + $this->groupCount;
    }
}
