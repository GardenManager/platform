<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Query;

use GardenManager\Identity\Tenancy\Application\IdPage;
use GardenManager\Identity\Tenancy\Application\UserProfiles;
use GardenManager\Identity\Tenancy\Application\View\GroupMembersView;
use GardenManager\Identity\Tenancy\Application\View\GroupMemberView;
use GardenManager\Identity\Tenancy\Domain\Entity\GroupMember;
use GardenManager\Identity\Tenancy\Domain\Exception\GroupNotFound;
use GardenManager\Identity\Tenancy\Domain\Persistence\GroupMemberRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\GroupRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Uid\Ulid;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class ListGroupMembersQueryHandler
{
    public const int PAGE_SIZE = 50;

    public function __construct(
        private GroupRepository $groups,
        private GroupMemberRepository $members,
        private UserProfiles $profiles,
        private int $pageSize = self::PAGE_SIZE,
    ) {}

    public function __invoke(ListGroupMembersQuery $query): GroupMembersView
    {
        $this->groups->find($query->tenantId, $query->groupId) ?? throw GroupNotFound::withId($query->tenantId, $query->groupId);
        $page = IdPage::read(
            $query->after,
            $query->before,
            $this->pageSize,
            fn(?Ulid $after, int $limit): array => $this->members->ofGroupAfter($query->tenantId, $query->groupId, $after, $limit),
            fn(Ulid $before, int $limit): array => $this->members->ofGroupBefore($query->tenantId, $query->groupId, $before, $limit),
            static fn(GroupMember $member): Ulid => $member->id(),
        );

        return new GroupMembersView($this->profiles->attach($query->principal, $page->items, GroupMemberView::of(...)), $page->nextAfter, $page->previousBefore);
    }
}
