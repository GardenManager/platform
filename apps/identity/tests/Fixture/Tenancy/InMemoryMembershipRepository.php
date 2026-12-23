<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Fixture\Tenancy;

use GardenManager\Identity\Tenancy\Domain\Entity\Membership;
use GardenManager\Identity\Tenancy\Domain\Enum\MembershipRole;
use GardenManager\Identity\Tenancy\Domain\Persistence\MembershipRepository;
use GardenManager\Platform\Tenancy\Attribute\CrossTenant;
use LogicException;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

final class InMemoryMembershipRepository implements MembershipRepository
{
    /**
     * @var list<Membership>
     */
    private array $memberships = [];

    public function add(Membership $membership): void
    {
        $this->memberships[] = $membership;
    }

    public function ofTenantForShare(Ulid $tenantId): array
    {
        return array_values(array_filter($this->memberships, static fn(Membership $membership): bool => $membership->tenantId()->equals($tenantId)));
    }

    public function ownersOfTenantForUpdate(Ulid $tenantId): array
    {
        $owners = [];
        foreach ($this->ofTenantForShare($tenantId) as $membership) {
            match ($membership->role()) {
                MembershipRole::Owner => $owners[] = $membership,
                MembershipRole::Member => null,
            };
        }

        return $owners;
    }

    public function ownersOfTenant(Ulid $tenantId): array
    {
        return $this->ownersOfTenantForUpdate($tenantId);
    }

    public function ofUser(Ulid $tenantId, Uuid $userId): ?Membership
    {
        return $this->ofUserForUpdate($tenantId, $userId);
    }

    public function ofUserForShare(Ulid $tenantId, Uuid $userId): ?Membership
    {
        return $this->ofUserForUpdate($tenantId, $userId);
    }

    public function ofUserForUpdate(Ulid $tenantId, Uuid $userId): ?Membership
    {
        foreach ($this->ofTenantForShare($tenantId) as $membership) {
            if ($membership->userId()->equals($userId)) {
                return $membership;
            }
        }

        return null;
    }

    public function ofTenantAfter(Ulid $tenantId, ?Ulid $after, int $limit, ?Ulid $notInGroup = null, ?Ulid $withoutRole = null): array
    {
        $memberships = array_filter($this->listed($tenantId, $notInGroup, $withoutRole), static fn(Membership $membership): bool => null === $after || $membership->id()->toString() > $after->toString());

        return array_slice(array_values($memberships), 0, $limit);
    }

    public function ofTenantBefore(Ulid $tenantId, Ulid $before, int $limit, ?Ulid $notInGroup = null, ?Ulid $withoutRole = null): array
    {
        $memberships = array_filter($this->listed($tenantId, $notInGroup, $withoutRole), static fn(Membership $membership): bool => $membership->id()->toString() < $before->toString());

        return array_slice(array_reverse($memberships), 0, $limit);
    }

    public function matchingAfter(Ulid $tenantId, string $search, ?Ulid $after, int $limit): array
    {
        throw new LogicException('The memberships in memory know no names and no emails.');
    }

    public function matchingBefore(Ulid $tenantId, string $search, Ulid $before, int $limit): array
    {
        throw new LogicException('The memberships in memory know no names and no emails.');
    }

    public function hasAddress(Ulid $tenantId, string $address): bool
    {
        throw new LogicException('The memberships in memory know no names and no emails.');
    }

    public function remove(Membership $membership): void
    {
        $this->memberships = array_values(array_filter($this->memberships, static fn(Membership $kept): bool => $kept !== $membership));
    }

    /**
     * @return list<Membership> in the order of their ids
     */
    private function listed(Ulid $tenantId, ?Ulid $notInGroup, ?Ulid $withoutRole): array
    {
        if (null !== $notInGroup || null !== $withoutRole) {
            throw new LogicException('The memberships in memory know no groups and no roles.');
        }
        $memberships = $this->ofTenantForShare($tenantId);
        usort($memberships, static fn(Membership $a, Membership $b): int => $a->id()->toString() <=> $b->id()->toString());

        return $memberships;
    }

    /**
     * @return list<Membership>
     */
    #[CrossTenant(reason: 'A test reads every membership it stored in memory.')]
    public function all(): array
    {
        return $this->memberships;
    }

    public function tenantIdsOf(Uuid $userId): array
    {
        $tenants = array_map(static fn(Membership $membership): Ulid => $membership->tenantId(), array_values(array_filter($this->memberships, static fn(Membership $membership): bool => $membership->userId()->equals($userId))));
        usort($tenants, static fn(Ulid $a, Ulid $b): int => $a->toString() <=> $b->toString());

        return $tenants;
    }

    /**
     * @return list<string> the tenants in which the user has a membership, as canonical ULIDs
     */
    #[CrossTenant(reason: 'The tenants of a user span tenants.')]
    public function tenantsOf(Uuid $userId): array
    {
        $tenants = [];
        foreach ($this->memberships as $membership) {
            if ($membership->userId()->equals($userId)) {
                $tenants[] = $membership->tenantId()->toString();
            }
        }

        return $tenants;
    }
}
