<?php

declare(strict_types=1);

namespace GardenManager\Web\Tenancy\Application\View;

/**
 * A page of the tenants of the signed-in user, in the order of their ids, with the opaque cursors of the next and the
 * previous page, null at the ends.
 */
final readonly class MyTenants
{
    /**
     * @param list<MyTenant> $items
     */
    public function __construct(
        public array $items,
        public ?string $next = null,
        public ?string $previous = null,
    ) {}
}
