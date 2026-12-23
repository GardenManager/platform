<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Application\View;

/**
 * A page of the members of a tenant in the order they joined it, with the opaque cursors of the next and the previous
 * page, null at the ends.
 */
final readonly class TenantMembers
{
    /**
     * @param list<TenantMember> $items
     */
    public function __construct(
        public array $items,
        public ?string $next = null,
        public ?string $previous = null,
    ) {}
}
