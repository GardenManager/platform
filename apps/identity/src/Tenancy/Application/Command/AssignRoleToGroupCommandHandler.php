<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Identity\Tenancy\Application\RoleAssigner;
use GardenManager\Identity\Tenancy\Domain\Exception\GroupNotFound;
use GardenManager\Identity\Tenancy\Domain\Exception\RoleNotFound;
use GardenManager\Identity\Tenancy\Domain\Persistence\GroupRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\RoleAssignmentRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\RoleRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\TenantRepository;
use GardenManager\Platform\Tenancy\Exception\TenantNotFound;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class AssignRoleToGroupCommandHandler
{
    public function __construct(
        private TenantRepository $tenants,
        private GroupRepository $groups,
        private RoleRepository $roles,
        private RoleAssignmentRepository $assignments,
        private RoleAssigner $assigner,
    ) {}

    /**
     * Assigns the role with the tenant, the group and then the role locked, the order of every command that locks two of
     * them, so that neither the group nor the role goes meanwhile.
     */
    public function __invoke(AssignRoleToGroupCommand $command): void
    {
        $tenant = $this->tenants->findForShare($command->tenantId) ?? throw TenantNotFound::tenant($command->tenantId);
        $group = $this->groups->findForShare($command->tenantId, $command->groupId);
        $role = $this->roles->findForUpdate($command->tenantId, $command->roleId) ?? throw RoleNotFound::withId($command->tenantId, $command->roleId);
        if (null === $group) {
            throw GroupNotFound::withId($command->tenantId, $command->groupId);
        }
        $existing = $this->assignments->toGroupForUpdate($command->tenantId, $command->roleId, $command->groupId);
        $this->assigner->assign($command->principal, $tenant, $role, $group, $existing);
    }
}
