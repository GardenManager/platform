<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application;

use DateTimeImmutable;
use GardenManager\Identity\Tenancy\Domain\Entity\Role;
use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use GardenManager\Identity\Tenancy\Domain\Enum\DefaultRole;
use GardenManager\Identity\Tenancy\Domain\Persistence\RoleRepository;
use GardenManager\Platform\Cqrs\Authorization\Principal;

/**
 * Gives a provisioning tenant the default roles in the transaction of a command, inside the tenant, and takes them back,
 * with the grant or revocation of each permission in the audit log of the tenant. No event names them before the tenant
 * is active.
 */
final readonly class DefaultRoles
{
    public function __construct(
        private RoleRepository $roles,
        private RoleAccess $access,
        private PermissionAudit $audit,
    ) {}

    /**
     * Creates the default roles that the tenant has not got yet; their access is granted separately.
     */
    public function createIn(Tenant $tenant, DateTimeImmutable $now): void
    {
        $existing = array_map(static fn(Role $role): ?DefaultRole => $role->defaultRole(), $this->roles->ofTenantForShare($tenant->tenantId()));
        foreach (DefaultRole::cases() as $default) {
            if (in_array($default, $existing, true)) {
                continue;
            }
            $role = Role::default($tenant, Role::newId(), $default, $now);
            $this->roles->add($role);
            $this->audit->grantedToRole($role, $role->permissions());
        }
    }

    /**
     * Removes every role of the tenant, which has no others, and their access before the commit.
     */
    public function removeFrom(Tenant $tenant, Principal $actor): void
    {
        foreach ($this->roles->ofTenantForShare($tenant->tenantId()) as $role) {
            $this->roles->remove($role);
            $this->audit->revokedFromRole($role, $role->permissions());
            $this->access->removeNow($actor, $role);
        }
    }
}
