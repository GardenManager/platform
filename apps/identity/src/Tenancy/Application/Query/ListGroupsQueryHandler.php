<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Query;

use GardenManager\Identity\Tenancy\Application\IdPage;
use GardenManager\Identity\Tenancy\Application\View\GroupsView;
use GardenManager\Identity\Tenancy\Application\View\GroupView;
use GardenManager\Identity\Tenancy\Domain\Entity\Group;
use GardenManager\Identity\Tenancy\Domain\Persistence\GroupRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Uid\Ulid;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class ListGroupsQueryHandler
{
    public const int PAGE_SIZE = 50;

    public function __construct(
        private GroupRepository $groups,
        private int $pageSize = self::PAGE_SIZE,
    ) {}

    public function __invoke(ListGroupsQuery $query): GroupsView
    {
        $page = IdPage::read(
            $query->after,
            $query->before,
            $this->pageSize,
            fn(?Ulid $after, int $limit): array => $this->groups->ofTenantAfter($query->tenantId, $after, $limit),
            fn(Ulid $before, int $limit): array => $this->groups->ofTenantBefore($query->tenantId, $before, $limit),
            static fn(Group $group): Ulid => $group->id(),
        );

        return new GroupsView(array_map(GroupView::of(...), $page->items), $page->nextAfter, $page->previousBefore);
    }
}
