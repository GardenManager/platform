<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\Persistence;

use GardenManager\Identity\Tenancy\Domain\Entity\Role;
use Symfony\Component\Uid\Ulid;

/**
 * The roles of the tenants. Row-level security shows them inside their tenant only.
 */
interface RoleRepository
{
    public function add(Role $role): void;

    public function find(Ulid $tenantId, Ulid $roleId): ?Role;

    /**
     * The role, its row locked for update until the transaction ends.
     */
    public function findForUpdate(Ulid $tenantId, Ulid $roleId): ?Role;

    /**
     * The role, its row locked for share until the transaction ends.
     */
    public function findForShare(Ulid $tenantId, Ulid $roleId): ?Role;

    /**
     * The role of the tenant's own with that name.
     */
    public function findNamed(Ulid $tenantId, string $name): ?Role;

    /**
     * The roles of the tenant, their rows locked for share until the transaction ends, so that none is removed or
     * changed meanwhile.
     *
     * @return list<Role>
     */
    public function ofTenantForShare(Ulid $tenantId): array;

    /**
     * The first $limit roles of the tenant in ascending order of their ids after $after, or from the first; with
     * $unassignedToMembership or $unassignedToGroup, only those that are not assigned to it.
     *
     * @return list<Role>
     */
    public function ofTenantAfter(Ulid $tenantId, ?Ulid $after, int $limit, ?Ulid $unassignedToMembership = null, ?Ulid $unassignedToGroup = null): array;

    /**
     * The last $limit roles of the tenant before $before, in descending order of their ids; with
     * $unassignedToMembership or $unassignedToGroup, only those that are not assigned to it.
     *
     * @return list<Role>
     */
    public function ofTenantBefore(Ulid $tenantId, Ulid $before, int $limit, ?Ulid $unassignedToMembership = null, ?Ulid $unassignedToGroup = null): array;

    public function remove(Role $role): void;
}
