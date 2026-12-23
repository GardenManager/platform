<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Application\View;

/**
 * A page of the groups of a tenant, with the opaque cursors of the next and the previous page, null at the ends.
 */
final readonly class Groups
{
    /**
     * @param list<Group> $items
     */
    public function __construct(
        public array $items,
        public ?string $next = null,
        public ?string $previous = null,
    ) {}
}
