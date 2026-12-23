<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Query;

use GardenManager\Identity\Tenancy\Application\TenantMembers;
use GardenManager\Identity\Tenancy\Application\View\TenantMembersView;
use GardenManager\Identity\Tenancy\Domain\Exception\RoleNotFound;
use GardenManager\Identity\Tenancy\Domain\Persistence\RoleRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class ListRoleMemberCandidatesQueryHandler
{
    public function __construct(
        private RoleRepository $roles,
        private TenantMembers $members,
    ) {}

    public function __invoke(ListRoleMemberCandidatesQuery $query): TenantMembersView
    {
        $this->roles->find($query->tenantId, $query->roleId) ?? throw RoleNotFound::withId($query->tenantId, $query->roleId);

        return $this->members->page($query->principal, $query->tenantId, $query->after, $query->before, withoutRole: $query->roleId);
    }
}
