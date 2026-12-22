<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application;

use DateTimeImmutable;
use GardenManager\Identity\Tenancy\Domain\Entity\Role;
use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use GardenManager\Identity\Tenancy\Domain\Enum\DefaultRole;
use GardenManager\Identity\Tenancy\Domain\Persistence\RoleRepository;

/**
 * Gives a new tenant the default roles in the transaction of a command: their rows, their events and the grant of each
 * permission in the audit log of the tenant. The command grants their access after its commit.
 */
final readonly class DefaultRoles
{
    public function __construct(
        private RoleRepository $roles,
        private TenancyEvents $events,
        private PermissionAudit $audit,
    ) {}

    /**
     * @return list<Role> the default roles, in the order of DefaultRole
     */
    public function createIn(Tenant $tenant, DateTimeImmutable $now): array
    {
        $roles = [];
        foreach (DefaultRole::cases() as $default) {
            $role = Role::default($tenant, Role::newId(), $default, $now);
            $this->roles->add($role);
            $this->events->roleCreated($role);
            $this->audit->grantedToRole($role, $role->permissions());
            $roles[] = $role;
        }

        return $roles;
    }
}
