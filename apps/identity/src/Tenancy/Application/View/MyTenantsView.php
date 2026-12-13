<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\View;

use Symfony\Component\Uid\Ulid;

/**
 * A page of the tenants of the principal: the next page starts after the tenant $nextAfter, the previous one ends
 * before the tenant $previousBefore, each null when there is no such page.
 */
final readonly class MyTenantsView
{
    /**
     * @param list<MyTenantView> $items
     */
    public function __construct(
        public array $items,
        public ?Ulid $nextAfter,
        public ?Ulid $previousBefore,
    ) {}
}
