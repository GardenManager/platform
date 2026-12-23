<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Identity\Tenancy\Application\RoleAssigner;
use GardenManager\Identity\Tenancy\Domain\Exception\MembershipNotFound;
use GardenManager\Identity\Tenancy\Domain\Exception\RoleNotFound;
use GardenManager\Identity\Tenancy\Domain\Persistence\MembershipRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\RoleAssignmentRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\RoleRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\TenantRepository;
use GardenManager\Platform\Tenancy\Exception\TenantNotFound;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class AssignRoleToMemberCommandHandler
{
    public function __construct(
        private TenantRepository $tenants,
        private MembershipRepository $memberships,
        private RoleRepository $roles,
        private RoleAssignmentRepository $assignments,
        private RoleAssigner $assigner,
    ) {}

    /**
     * Assigns the role with the tenant, the membership and then the role locked, the order of every command that locks
     * two of them, so that neither the member nor the role goes meanwhile.
     */
    public function __invoke(AssignRoleToMemberCommand $command): void
    {
        $tenant = $this->tenants->findForShare($command->tenantId) ?? throw TenantNotFound::tenant($command->tenantId);
        $membership = $this->memberships->ofUserForShare($command->tenantId, $command->userId);
        $role = $this->roles->findForUpdate($command->tenantId, $command->roleId) ?? throw RoleNotFound::withId($command->tenantId, $command->roleId);
        if (null === $membership) {
            throw MembershipNotFound::ofUser($command->tenantId, $command->userId);
        }
        $existing = $this->assignments->toMemberForUpdate($command->tenantId, $command->roleId, $command->userId);
        $this->assigner->assign($command->principal, $tenant, $role, $membership, $existing);
    }
}
