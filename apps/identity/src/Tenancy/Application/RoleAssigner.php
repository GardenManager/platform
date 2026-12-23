<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application;

use GardenManager\Identity\Tenancy\Domain\Entity\Group;
use GardenManager\Identity\Tenancy\Domain\Entity\Membership;
use GardenManager\Identity\Tenancy\Domain\Entity\Role;
use GardenManager\Identity\Tenancy\Domain\Entity\RoleAssignment;
use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use GardenManager\Identity\Tenancy\Domain\Exception\RoleFull;
use GardenManager\Identity\Tenancy\Domain\Persistence\RoleAssignmentRepository;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use Psr\Clock\ClockInterface;

/**
 * Assigns a role in the transaction of a command that holds the locks of the tenant, of the member or the group and of
 * the role, taken in this order, with the event and the record in the audit log.
 */
final readonly class RoleAssigner
{
    public function __construct(
        private RoleAssignmentRepository $assignments,
        private TenancyEvents $events,
        private PermissionAudit $audit,
        private RoleAccess $access,
        private ClockInterface $clock,
    ) {}

    /**
     * Assigns the role and grants it once the transaction commits. An assignment that exists already only has its tuple
     * written again.
     *
     * @param RoleAssignment|null $existing the assignment of the role to the assignee
     *
     * @throws RoleFull
     */
    public function assign(Principal $actor, Tenant $tenant, Role $role, Membership|Group $assignee, ?RoleAssignment $existing): void
    {
        $assignment = $existing ?? $this->add($tenant, $role, $assignee);
        $this->access->assignAfterCommit($actor, $assignment);
    }

    private function add(Tenant $tenant, Role $role, Membership|Group $assignee): RoleAssignment
    {
        if ($this->assignments->assigneesOf($tenant->tenantId(), $role->id())->total() >= RoleAssignment::MAX_PER_ROLE) {
            throw RoleFull::of($tenant->tenantId(), $role->id());
        }
        $assignment = RoleAssignment::of($tenant, RoleAssignment::newId(), $role, $assignee, $this->clock->now());
        $this->assignments->add($assignment);
        $this->events->roleAssigned($assignment);
        $this->audit->assigned($assignment);

        return $assignment;
    }
}
