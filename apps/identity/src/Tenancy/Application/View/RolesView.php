<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\View;

use Symfony\Component\Uid\Ulid;

/**
 * A page of the roles of the tenant: the next page starts after the role $nextAfter, the previous one ends before the
 * role $previousBefore, each null when there is no such page.
 */
final readonly class RolesView
{
    /**
     * @param list<RoleView> $items
     */
    public function __construct(
        public array $items,
        public ?Ulid $nextAfter,
        public ?Ulid $previousBefore,
    ) {}
}
