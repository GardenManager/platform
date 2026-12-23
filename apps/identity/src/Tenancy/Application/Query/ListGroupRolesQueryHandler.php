<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Query;

use GardenManager\Identity\Tenancy\Application\View\AssignedRoleView;
use GardenManager\Identity\Tenancy\Domain\Entity\RoleAssignment;
use GardenManager\Identity\Tenancy\Domain\Exception\GroupNotFound;
use GardenManager\Identity\Tenancy\Domain\Persistence\GroupRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\RoleAssignmentRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class ListGroupRolesQueryHandler
{
    public function __construct(
        private GroupRepository $groups,
        private RoleAssignmentRepository $assignments,
    ) {}

    /**
     * @return list<AssignedRoleView>
     */
    public function __invoke(ListGroupRolesQuery $query): array
    {
        $this->groups->find($query->tenantId, $query->groupId) ?? throw GroupNotFound::withId($query->tenantId, $query->groupId);

        return array_map(
            static fn(RoleAssignment $assignment): AssignedRoleView => AssignedRoleView::of($assignment->role()),
            $this->assignments->ofGroup($query->tenantId, $query->groupId),
        );
    }
}
