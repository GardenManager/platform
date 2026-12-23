<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\View;

use Symfony\Component\Uid\Ulid;

/**
 * A page of the members and groups that a role is assigned to, in the order they were assigned it, with how many there
 * are in all and the positions of the next and the previous page, each null when there is no such page.
 */
final readonly class RoleAssigneesView
{
    /**
     * @param list<RoleAssigneeView> $items
     */
    public function __construct(
        public array $items,
        public int $memberCount,
        public int $groupCount,
        public ?Ulid $nextAfter,
        public ?Ulid $previousBefore,
    ) {}
}
