<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Application\View;

/**
 * A page of members in the order they joined, with the opaque cursors of the next and the previous page, null at the
 * ends.
 */
final readonly class Members
{
    /**
     * @param list<Member> $items
     */
    public function __construct(
        public array $items,
        public ?string $next = null,
        public ?string $previous = null,
    ) {}
}
