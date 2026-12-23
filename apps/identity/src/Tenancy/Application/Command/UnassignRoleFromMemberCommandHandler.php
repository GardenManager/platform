<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Identity\Tenancy\Application\RoleAccess;
use GardenManager\Identity\Tenancy\Application\RoleAssignmentRemoval;
use GardenManager\Identity\Tenancy\Domain\Exception\RoleAssignmentNotFound;
use GardenManager\Identity\Tenancy\Domain\Exception\RoleNotFound;
use GardenManager\Identity\Tenancy\Domain\Persistence\RoleAssignmentRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\RoleRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class UnassignRoleFromMemberCommandHandler
{
    public function __construct(
        private RoleRepository $roles,
        private RoleAssignmentRepository $assignments,
        private RoleAssignmentRemoval $removal,
        private RoleAccess $access,
    ) {}

    /**
     * Removes the assignment with the role locked, and deletes its tuple before the commit.
     */
    public function __invoke(UnassignRoleFromMemberCommand $command): void
    {
        $this->roles->findForUpdate($command->tenantId, $command->roleId) ?? throw RoleNotFound::withId($command->tenantId, $command->roleId);
        $assignment = $this->assignments->toMemberForUpdate($command->tenantId, $command->roleId, $command->userId)
            ?? throw RoleAssignmentNotFound::toUser($command->tenantId, $command->roleId, $command->userId);
        $this->removal->remove($assignment);
        $this->access->unassignNow($command->principal, $assignment);
    }
}
