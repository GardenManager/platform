<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Identity\Tenancy\Application\PermissionAudit;
use GardenManager\Identity\Tenancy\Application\RoleAccess;
use GardenManager\Identity\Tenancy\Application\TenancyEvents;
use GardenManager\Identity\Tenancy\Domain\Exception\RoleInUse;
use GardenManager\Identity\Tenancy\Domain\Exception\RoleNotFound;
use GardenManager\Identity\Tenancy\Domain\Persistence\RoleAssignmentRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\RoleRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class DeleteRoleCommandHandler
{
    public function __construct(
        private RoleRepository $roles,
        private RoleAssignmentRepository $assignments,
        private TenancyEvents $events,
        private RoleAccess $access,
        private PermissionAudit $audit,
    ) {}

    /**
     * Removes the role and its assignments with their rows locked, unless it is assigned to someone and the command does
     * not confirm it, and deletes its permissions and assignments before the commit.
     */
    public function __invoke(DeleteRoleCommand $command): void
    {
        $role = $this->roles->findForUpdate($command->tenantId, $command->roleId) ?? throw RoleNotFound::withId($command->tenantId, $command->roleId);
        $role->assertUnlocked();
        $assignees = $this->assignments->assigneesOf($command->tenantId, $command->roleId);
        if (!$command->confirmed && !$assignees->none()) {
            throw RoleInUse::by($command->tenantId, $command->roleId, $assignees);
        }
        foreach ($this->assignments->ofRoleForUpdate($command->tenantId, $command->roleId) as $assignment) {
            $this->audit->unassigned($assignment);
        }
        $this->assignments->removeAll($command->tenantId, $command->roleId);

        $this->roles->remove($role);
        $this->events->roleDeleted($role);
        $this->audit->revokedFromRole($role, $role->permissions());
        $this->access->removeNow($command->principal, $role);
    }
}
