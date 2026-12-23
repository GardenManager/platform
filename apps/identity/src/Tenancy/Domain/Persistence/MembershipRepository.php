<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\Persistence;

use GardenManager\Identity\Tenancy\Domain\Entity\Membership;
use GardenManager\Platform\Tenancy\Attribute\CrossTenant;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * The memberships. Row-level security shows them inside their tenant, and outside any tenant to their own user.
 */
interface MembershipRepository
{
    public function add(Membership $membership): void;

    /**
     * The memberships of the tenant, their rows locked for share until the transaction ends, so that none is removed
     * or changed meanwhile.
     *
     * @return list<Membership>
     */
    public function ofTenantForShare(Ulid $tenantId): array;

    /**
     * The owner memberships of the tenant, their rows locked for update in the order of their ids until the
     * transaction ends.
     *
     * @return list<Membership>
     */
    public function ownersOfTenantForUpdate(Ulid $tenantId): array;

    /**
     * The owner memberships of the tenant in the order of their ids.
     *
     * @return list<Membership>
     */
    public function ownersOfTenant(Ulid $tenantId): array;

    public function ofUser(Ulid $tenantId, Uuid $userId): ?Membership;

    /**
     * The membership of the user in the tenant, its row locked for share until the transaction ends, so that it is not
     * removed meanwhile.
     */
    public function ofUserForShare(Ulid $tenantId, Uuid $userId): ?Membership;

    /**
     * The membership of the user in the tenant, its row locked for update until the transaction ends.
     */
    public function ofUserForUpdate(Ulid $tenantId, Uuid $userId): ?Membership;

    /**
     * The first $limit memberships of the tenant in ascending order of their ids after $after, or from the first; with
     * $notInGroup, only those of users who are not in that group, with $withoutRole only those that the role is not
     * assigned to.
     *
     * @return list<Membership>
     */
    public function ofTenantAfter(Ulid $tenantId, ?Ulid $after, int $limit, ?Ulid $notInGroup = null, ?Ulid $withoutRole = null): array;

    /**
     * The last $limit memberships of the tenant before $before, in descending order of their ids; with $notInGroup, only
     * those of users who are not in that group, with $withoutRole only those that the role is not assigned to.
     *
     * @return list<Membership>
     */
    public function ofTenantBefore(Ulid $tenantId, Ulid $before, int $limit, ?Ulid $notInGroup = null, ?Ulid $withoutRole = null): array;

    /**
     * The first $limit memberships of the tenant in ascending order of their ids after $after, or from the first, of
     * users whose record has $search in its name or its email, in any case.
     *
     * @return list<Membership>
     */
    public function matchingAfter(Ulid $tenantId, string $search, ?Ulid $after, int $limit): array;

    /**
     * The last $limit memberships of the tenant before $before, in descending order of their ids, of users whose record
     * has $search in its name or its email, in any case.
     *
     * @return list<Membership>
     */
    public function matchingBefore(Ulid $tenantId, string $search, Ulid $before, int $limit): array;

    /**
     * Whether a member of the tenant has the address in their user record, in any case; the address is in the form of
     * Invitation::address().
     */
    public function hasAddress(Ulid $tenantId, string $address): bool;

    /**
     * The tenants of which the user is a member, in the order of their ids. It reads outside every tenant, where the
     * policy shows the acting principal their own memberships only.
     *
     * @return list<Ulid>
     */
    #[CrossTenant(reason: 'A login finds the tenants of its user.')]
    public function tenantIdsOf(Uuid $userId): array;

    public function remove(Membership $membership): void;
}
