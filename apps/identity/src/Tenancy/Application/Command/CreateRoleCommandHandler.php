<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Identity\Tenancy\Application\PermissionAudit;
use GardenManager\Identity\Tenancy\Application\TenancyAccess;
use GardenManager\Identity\Tenancy\Application\TenancyEvents;
use GardenManager\Identity\Tenancy\Domain\Entity\Role;
use GardenManager\Identity\Tenancy\Domain\Enum\RolePermission;
use GardenManager\Identity\Tenancy\Domain\Exception\RoleNameTaken;
use GardenManager\Identity\Tenancy\Domain\Persistence\RoleRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\TenantRepository;
use GardenManager\Platform\Tenancy\Exception\TenantNotFound;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class CreateRoleCommandHandler
{
    public function __construct(
        private TenantRepository $tenants,
        private RoleRepository $roles,
        private ClockInterface $clock,
        private TenancyEvents $events,
        private TenancyAccess $access,
        private PermissionAudit $audit,
    ) {}

    /**
     * Adds the role with the tenant locked, so that no other role takes its name meanwhile, and grants its permissions
     * once the transaction commits.
     */
    public function __invoke(CreateRoleCommand $command): void
    {
        $tenant = $this->tenants->findForUpdate($command->tenantId) ?? throw TenantNotFound::tenant($command->tenantId);
        $name = trim($command->name);
        if (null !== $this->roles->findNamed($command->tenantId, $name)) {
            throw RoleNameTaken::of($command->tenantId, $name);
        }

        $role = Role::custom($tenant, $command->roleId, $name, array_map(RolePermission::from(...), $command->permissions), $this->clock->now());
        $this->roles->add($role);
        $this->events->roleCreated($role);
        $this->audit->grantedToRole($role, $role->permissions());
        $this->access->grantAfterCommit($role);
    }
}
