<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Query;

use GardenManager\Identity\Tenancy\Application\TenantMembers;
use GardenManager\Identity\Tenancy\Application\View\TenantMembersView;
use GardenManager\Identity\Tenancy\Domain\Exception\GroupNotFound;
use GardenManager\Identity\Tenancy\Domain\Persistence\GroupRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class ListGroupCandidatesQueryHandler
{
    public function __construct(
        private GroupRepository $groups,
        private TenantMembers $members,
    ) {}

    public function __invoke(ListGroupCandidatesQuery $query): TenantMembersView
    {
        $this->groups->find($query->tenantId, $query->groupId) ?? throw GroupNotFound::withId($query->tenantId, $query->groupId);

        return $this->members->page($query->principal, $query->tenantId, $query->after, $query->before, $query->groupId);
    }
}
