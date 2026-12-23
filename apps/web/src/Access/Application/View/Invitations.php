<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Application\View;

/**
 * A page of the invitations of a tenant, the newest first, with the opaque cursors of the next and the previous page,
 * null at the ends.
 */
final readonly class Invitations
{
    /**
     * @param list<Invitation> $items
     */
    public function __construct(
        public array $items,
        public ?string $next = null,
        public ?string $previous = null,
    ) {}
}
