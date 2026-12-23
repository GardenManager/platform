<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Query;

use GardenManager\Identity\Tenancy\Application\TenantGroups;
use GardenManager\Identity\Tenancy\Application\View\GroupsView;
use GardenManager\Identity\Tenancy\Domain\Exception\RoleNotFound;
use GardenManager\Identity\Tenancy\Domain\Persistence\RoleRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class ListRoleGroupCandidatesQueryHandler
{
    public function __construct(
        private RoleRepository $roles,
        private TenantGroups $groups,
    ) {}

    public function __invoke(ListRoleGroupCandidatesQuery $query): GroupsView
    {
        $this->roles->find($query->tenantId, $query->roleId) ?? throw RoleNotFound::withId($query->tenantId, $query->roleId);

        return $this->groups->page($query->tenantId, $query->after, $query->before, $query->roleId);
    }
}
