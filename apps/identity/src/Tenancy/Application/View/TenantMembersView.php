<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\View;

use Symfony\Component\Uid\Ulid;

/**
 * A page of the members of a tenant in the order they joined it, with the positions of the next and the previous page,
 * each null when there is no such page.
 */
final readonly class TenantMembersView
{
    /**
     * @param list<TenantMemberView> $items
     */
    public function __construct(
        public array $items,
        public ?Ulid $nextAfter,
        public ?Ulid $previousBefore,
    ) {}
}
