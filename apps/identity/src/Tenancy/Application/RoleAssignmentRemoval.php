<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application;

use GardenManager\Identity\Tenancy\Domain\Entity\RoleAssignment;
use GardenManager\Identity\Tenancy\Domain\Persistence\RoleAssignmentRepository;

/**
 * Removes assignments of roles that stay, in the transaction of a command that holds the locks of their rows, with the
 * event and the record in the audit log of each. The command revokes their access before the commit.
 */
final readonly class RoleAssignmentRemoval
{
    public function __construct(
        private RoleAssignmentRepository $assignments,
        private TenancyEvents $events,
        private PermissionAudit $audit,
    ) {}

    public function remove(RoleAssignment ...$assignments): void
    {
        foreach ($assignments as $assignment) {
            $this->assignments->remove($assignment);
            $this->events->roleUnassigned($assignment);
            $this->audit->unassigned($assignment);
        }
    }
}
