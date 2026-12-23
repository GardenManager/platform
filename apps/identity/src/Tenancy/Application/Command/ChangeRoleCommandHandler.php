<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Identity\Tenancy\Application\PermissionAudit;
use GardenManager\Identity\Tenancy\Application\RoleAccess;
use GardenManager\Identity\Tenancy\Application\TenancyEvents;
use GardenManager\Identity\Tenancy\Domain\Enum\RolePermission;
use GardenManager\Identity\Tenancy\Domain\Exception\RoleNameTaken;
use GardenManager\Identity\Tenancy\Domain\Exception\RoleNotFound;
use GardenManager\Identity\Tenancy\Domain\Persistence\RoleRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\TenantRepository;
use GardenManager\Platform\Api\Exception\VersionStale;
use GardenManager\Platform\Tenancy\Exception\TenantNotFound;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class ChangeRoleCommandHandler
{
    public function __construct(
        private TenantRepository $tenants,
        private RoleRepository $roles,
        private ClockInterface $clock,
        private TenancyEvents $events,
        private RoleAccess $access,
        private PermissionAudit $audit,
    ) {}

    /**
     * Changes the role with the tenant and then the role locked. The permissions it loses are revoked before the
     * commit, those it gains granted after it. A change to what the role is already reports nothing.
     */
    public function __invoke(ChangeRoleCommand $command): void
    {
        $this->tenants->findForUpdate($command->tenantId) ?? throw TenantNotFound::tenant($command->tenantId);
        $role = $this->roles->findForUpdate($command->tenantId, $command->roleId) ?? throw RoleNotFound::withId($command->tenantId, $command->roleId);
        $role->assertUnlocked();
        VersionStale::unlessCurrent($command->expectedVersion, $role->version());
        $name = null === $command->name ? null : trim($command->name);
        $named = null === $name ? null : $this->roles->findNamed($command->tenantId, $name);
        if (null !== $name && null !== $named && !$named->id()->equals($role->id())) {
            throw RoleNameTaken::of($command->tenantId, $name);
        }

        $change = $role->change($name, null === $command->permissions ? null : array_map(RolePermission::from(...), $command->permissions), $this->clock->now());
        if (!$change->changed) {
            return;
        }
        $this->events->roleChanged($role);
        $this->audit->revokedFromRole($role, $change->revoked);
        $this->audit->grantedToRole($role, $change->granted);
        $this->access->grantAfterCommit($command->principal, $role, $change->granted);
        $this->access->revokeNow($command->principal, $role, $change->revoked);
    }
}
