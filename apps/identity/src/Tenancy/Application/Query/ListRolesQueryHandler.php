<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Query;

use GardenManager\Identity\Tenancy\Application\IdPage;
use GardenManager\Identity\Tenancy\Application\View\RolesView;
use GardenManager\Identity\Tenancy\Application\View\RoleView;
use GardenManager\Identity\Tenancy\Domain\Entity\Role;
use GardenManager\Identity\Tenancy\Domain\Exception\GroupNotFound;
use GardenManager\Identity\Tenancy\Domain\Exception\MembershipNotFound;
use GardenManager\Identity\Tenancy\Domain\Persistence\GroupRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\MembershipRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\RoleRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Uid\Ulid;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class ListRolesQueryHandler
{
    public const int PAGE_SIZE = 50;

    public function __construct(
        private RoleRepository $roles,
        private MembershipRepository $memberships,
        private GroupRepository $groups,
        private int $pageSize = self::PAGE_SIZE,
    ) {}

    public function __invoke(ListRolesQuery $query): RolesView
    {
        $member = null === $query->unassignedToMember ? null : ($this->memberships->ofUser($query->tenantId, $query->unassignedToMember) ?? throw MembershipNotFound::ofUser($query->tenantId, $query->unassignedToMember));
        $group = null === $query->unassignedToGroup ? null : ($this->groups->find($query->tenantId, $query->unassignedToGroup) ?? throw GroupNotFound::withId($query->tenantId, $query->unassignedToGroup));
        $page = IdPage::read(
            $query->after,
            $query->before,
            $this->pageSize,
            fn(?Ulid $after, int $limit): array => $this->roles->ofTenantAfter($query->tenantId, $after, $limit, $member?->id(), $group?->id()),
            fn(Ulid $before, int $limit): array => $this->roles->ofTenantBefore($query->tenantId, $before, $limit, $member?->id(), $group?->id()),
            static fn(Role $role): Ulid => $role->id(),
        );

        return new RolesView(array_map(RoleView::of(...), $page->items), $page->nextAfter, $page->previousBefore);
    }
}
