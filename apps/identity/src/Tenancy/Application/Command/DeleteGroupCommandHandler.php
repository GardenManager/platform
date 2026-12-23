<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Identity\Tenancy\Application\GroupAccess;
use GardenManager\Identity\Tenancy\Application\PermissionAudit;
use GardenManager\Identity\Tenancy\Application\RoleAssignmentRemoval;
use GardenManager\Identity\Tenancy\Application\TenancyEvents;
use GardenManager\Identity\Tenancy\Domain\Exception\GroupInUse;
use GardenManager\Identity\Tenancy\Domain\Exception\GroupNotFound;
use GardenManager\Identity\Tenancy\Domain\Persistence\GroupMemberRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\GroupRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\RoleAssignmentRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class DeleteGroupCommandHandler
{
    public function __construct(
        private GroupRepository $groups,
        private GroupMemberRepository $members,
        private RoleAssignmentRepository $assignments,
        private RoleAssignmentRemoval $removal,
        private TenancyEvents $events,
        private GroupAccess $access,
        private PermissionAudit $audit,
    ) {}

    /**
     * Removes the group, its members and the assignments of its roles with its row locked, unless it has members or holds
     * a role and the command does not confirm it, and deletes its tuples before the commit.
     */
    public function __invoke(DeleteGroupCommand $command): void
    {
        $group = $this->groups->findForUpdate($command->tenantId, $command->groupId) ?? throw GroupNotFound::withId($command->tenantId, $command->groupId);
        $assignments = $this->assignments->ofGroupForUpdate($command->tenantId, $command->groupId);
        if (!$command->confirmed && ($group->memberCount() > 0 || [] !== $assignments)) {
            throw GroupInUse::by($command->tenantId, $command->groupId, $group->memberCount(), count($assignments));
        }
        $this->removal->remove(...$assignments);

        foreach ($this->members->ofGroup($command->tenantId, $command->groupId) as $member) {
            $this->audit->leftGroup($member);
        }
        $this->members->removeAll($command->tenantId, $command->groupId);
        $this->groups->remove($group);
        $this->events->groupDeleted($group);
        $this->access->removeNow($command->principal, $group, ...$assignments);
    }
}
