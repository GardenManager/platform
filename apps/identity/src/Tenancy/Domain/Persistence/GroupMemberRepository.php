<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\Persistence;

use GardenManager\Identity\Tenancy\Domain\Entity\GroupMember;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * The members of the groups of the tenants. Row-level security shows them inside their tenant only.
 */
interface GroupMemberRepository
{
    public function add(GroupMember $member): void;

    public function ofUser(Ulid $tenantId, Ulid $groupId, Uuid $userId): ?GroupMember;

    /**
     * The user in every group of the tenant that they are in, with what the database holds now.
     *
     * @return list<GroupMember>
     */
    public function ofUserInTenant(Ulid $tenantId, Uuid $userId): array;

    /**
     * The member of a group, its row locked for share until the transaction ends.
     */
    public function findForShare(Ulid $tenantId, Ulid $memberId): ?GroupMember;

    /**
     * The first $limit members of the groups of the tenant, in the order of their ids.
     *
     * @return list<GroupMember>
     */
    public function ofTenant(Ulid $tenantId, int $limit): array;

    /**
     * @return list<GroupMember> in the order of their ids
     */
    public function ofGroup(Ulid $tenantId, Ulid $groupId): array;

    /**
     * The first $limit members of the group in ascending order of their ids after $after, or from the first.
     *
     * @return list<GroupMember>
     */
    public function ofGroupAfter(Ulid $tenantId, Ulid $groupId, ?Ulid $after, int $limit): array;

    /**
     * The last $limit members of the group before $before, in descending order of their ids.
     *
     * @return list<GroupMember>
     */
    public function ofGroupBefore(Ulid $tenantId, Ulid $groupId, Ulid $before, int $limit): array;

    public function remove(GroupMember $member): void;

    /**
     * Removes every member of the group at once, without waiting for a flush.
     */
    public function removeAll(Ulid $tenantId, Ulid $groupId): void;
}
