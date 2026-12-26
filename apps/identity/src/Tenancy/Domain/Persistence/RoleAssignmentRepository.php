<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\Persistence;

use GardenManager\Identity\Tenancy\Domain\Entity\RoleAssignment;
use GardenManager\Identity\Tenancy\Domain\ValueObject\RoleAssignees;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * The members and groups that the roles of the tenants are assigned to. Row-level security shows them inside their
 * tenant only. A method that locks rows locks them in the order of their ids, after the role, the membership or the group
 * that its caller holds.
 */
interface RoleAssignmentRepository
{
    public function add(RoleAssignment $assignment): void;

    /**
     * The assignment, its row locked for share until the transaction ends.
     */
    public function findForShare(Ulid $tenantId, Ulid $assignmentId): ?RoleAssignment;

    /**
     * The assignment of the role to the member, its row locked for update until the transaction ends.
     */
    public function toMemberForUpdate(Ulid $tenantId, Ulid $roleId, Uuid $userId): ?RoleAssignment;

    /**
     * The assignment of the role to the group, its row locked for update until the transaction ends.
     */
    public function toGroupForUpdate(Ulid $tenantId, Ulid $roleId, Ulid $groupId): ?RoleAssignment;

    /**
     * How many members and groups the role is assigned to.
     */
    public function assigneesOf(Ulid $tenantId, Ulid $roleId): RoleAssignees;

    /**
     * Every assignment of the role, their rows locked for update until the transaction ends.
     *
     * @return list<RoleAssignment>
     */
    public function ofRoleForUpdate(Ulid $tenantId, Ulid $roleId): array;

    /**
     * Every assignment of the role, their rows locked for share until the transaction ends.
     *
     * @return list<RoleAssignment>
     */
    public function ofRoleForShare(Ulid $tenantId, Ulid $roleId): array;

    /**
     * The first $limit assignments of the tenant, in the order of their ids.
     *
     * @return list<RoleAssignment>
     */
    public function ofTenant(Ulid $tenantId, int $limit): array;

    /**
     * Every assignment of a role to the member itself, their rows locked for update until the transaction ends.
     *
     * @return list<RoleAssignment>
     */
    public function ofMemberForUpdate(Ulid $tenantId, Uuid $userId): array;

    /**
     * Every assignment of a role to the group, their rows locked for update until the transaction ends.
     *
     * @return list<RoleAssignment>
     */
    public function ofGroupForUpdate(Ulid $tenantId, Ulid $groupId): array;

    /**
     * @return list<RoleAssignment> every assignment of a role to the group, in the order of their ids
     */
    public function ofGroup(Ulid $tenantId, Ulid $groupId): array;

    /**
     * Every assignment through which the user holds a role: to the member itself, and to each group the user is in.
     *
     * @return list<RoleAssignment> in the order of their ids
     */
    public function reaching(Ulid $tenantId, Uuid $userId): array;

    /**
     * The first $limit assignments of the role in ascending order of their ids after $after, or from the first.
     *
     * @return list<RoleAssignment>
     */
    public function ofRoleAfter(Ulid $tenantId, Ulid $roleId, ?Ulid $after, int $limit): array;

    /**
     * The last $limit assignments of the role before $before, in descending order of their ids.
     *
     * @return list<RoleAssignment>
     */
    public function ofRoleBefore(Ulid $tenantId, Ulid $roleId, Ulid $before, int $limit): array;

    public function remove(RoleAssignment $assignment): void;

    /**
     * Removes every assignment of the role at once, without waiting for a flush.
     */
    public function removeAll(Ulid $tenantId, Ulid $roleId): void;
}
