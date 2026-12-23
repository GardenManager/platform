<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\View;

use Symfony\Component\Uid\Ulid;

/**
 * A page of the groups of the tenant: the next page starts after the group $nextAfter, the previous one ends before the
 * group $previousBefore, each null when there is no such page.
 */
final readonly class GroupsView
{
    /**
     * @param list<GroupView> $items
     */
    public function __construct(
        public array $items,
        public ?Ulid $nextAfter,
        public ?Ulid $previousBefore,
    ) {}
}
