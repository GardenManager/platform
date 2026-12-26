<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\Persistence;

use GardenManager\Identity\Tenancy\Domain\Entity\Group;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * The groups of the tenants. Row-level security shows them inside their tenant only.
 */
interface GroupRepository
{
    public function add(Group $group): void;

    public function find(Ulid $tenantId, Ulid $groupId): ?Group;

    /**
     * The group, its row locked for update until the transaction ends, so that its members stay as they are.
     */
    public function findForUpdate(Ulid $tenantId, Ulid $groupId): ?Group;

    /**
     * The group, its row locked for share until the transaction ends.
     */
    public function findForShare(Ulid $tenantId, Ulid $groupId): ?Group;

    /**
     * The groups of the tenant, their rows locked for share in the order of their ids until the transaction ends, so that
     * none is removed and their members stay as they are.
     *
     * @return list<Group>
     */
    public function ofTenantForShare(Ulid $tenantId): array;

    public function findNamed(Ulid $tenantId, string $name): ?Group;

    /**
     * The groups of the tenant that the user is in, in the order of their ids.
     *
     * @return list<Group>
     */
    public function ofUser(Ulid $tenantId, Uuid $userId): array;

    /**
     * The groups of the tenant that the user is in, their rows locked for update in the order of their ids until the
     * transaction ends.
     *
     * @return list<Group>
     */
    public function ofUserForUpdate(Ulid $tenantId, Uuid $userId): array;

    /**
     * The first $limit groups of the tenant in ascending order of their ids after $after, or from the first;
     * with $withoutRole, only those that the role is not assigned to.
     *
     * @return list<Group>
     */
    public function ofTenantAfter(Ulid $tenantId, ?Ulid $after, int $limit, ?Ulid $withoutRole = null): array;

    /**
     * The last $limit groups of the tenant before $before, in descending order of their ids; with
     * $withoutRole, only those that the role is not assigned to.
     *
     * @return list<Group>
     */
    public function ofTenantBefore(Ulid $tenantId, Ulid $before, int $limit, ?Ulid $withoutRole = null): array;

    public function remove(Group $group): void;
}
