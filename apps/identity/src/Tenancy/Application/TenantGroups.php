<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application;

use GardenManager\Identity\Tenancy\Application\View\GroupsView;
use GardenManager\Identity\Tenancy\Application\View\GroupView;
use GardenManager\Identity\Tenancy\Domain\Entity\Group;
use GardenManager\Identity\Tenancy\Domain\Persistence\GroupRepository;
use Symfony\Component\Uid\Ulid;

/**
 * Pages of the groups of a tenant, of all of them or of those that a role is not assigned to.
 */
final readonly class TenantGroups
{
    public const int PAGE_SIZE = 50;

    public function __construct(
        private GroupRepository $groups,
        private int $pageSize = self::PAGE_SIZE,
    ) {}

    public function page(Ulid $tenantId, ?Ulid $after, ?Ulid $before, ?Ulid $withoutRole = null): GroupsView
    {
        $page = IdPage::read(
            $after,
            $before,
            $this->pageSize,
            fn(?Ulid $after, int $limit): array => $this->groups->ofTenantAfter($tenantId, $after, $limit, $withoutRole),
            fn(Ulid $before, int $limit): array => $this->groups->ofTenantBefore($tenantId, $before, $limit, $withoutRole),
            static fn(Group $group): Ulid => $group->id(),
        );

        return new GroupsView(array_map(GroupView::of(...), $page->items), $page->nextAfter, $page->previousBefore);
    }
}
