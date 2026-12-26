<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Fixture\Tenancy;

use GardenManager\Identity\Tenancy\Domain\Entity\GroupMember;
use GardenManager\Identity\Tenancy\Domain\Persistence\GroupMemberRepository;
use GardenManager\Platform\Tenancy\Attribute\CrossTenant;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

final class InMemoryGroupMemberRepository implements GroupMemberRepository
{
    /**
     * @var list<GroupMember>
     */
    private array $members = [];

    public function add(GroupMember $member): void
    {
        $this->members[] = $member;
    }

    public function ofUser(Ulid $tenantId, Ulid $groupId, Uuid $userId): ?GroupMember
    {
        return array_find($this->ofGroup($tenantId, $groupId), static fn(GroupMember $member): bool => $member->userId()->equals($userId));
    }

    public function ofUserInTenant(Ulid $tenantId, Uuid $userId): array
    {
        return array_values(array_filter($this->members, static fn(GroupMember $member): bool => $member->tenantId()->equals($tenantId) && $member->userId()->equals($userId)));
    }

    public function findForShare(Ulid $tenantId, Ulid $memberId): ?GroupMember
    {
        return array_find($this->members, static fn(GroupMember $member): bool => $member->tenantId()->equals($tenantId) && $member->id()->equals($memberId));
    }

    public function ofTenant(Ulid $tenantId, int $limit): array
    {
        return array_slice(array_values(array_filter($this->members, static fn(GroupMember $member): bool => $member->tenantId()->equals($tenantId))), 0, $limit);
    }

    public function ofGroup(Ulid $tenantId, Ulid $groupId): array
    {
        $members = array_values(array_filter($this->members, static fn(GroupMember $member): bool => $member->tenantId()->equals($tenantId) && $member->group()->id()->equals($groupId)));
        usort($members, static fn(GroupMember $a, GroupMember $b): int => $a->id()->toString() <=> $b->id()->toString());

        return $members;
    }

    public function ofGroupAfter(Ulid $tenantId, Ulid $groupId, ?Ulid $after, int $limit): array
    {
        $members = array_filter($this->ofGroup($tenantId, $groupId), static fn(GroupMember $member): bool => null === $after || $member->id()->toString() > $after->toString());

        return array_slice(array_values($members), 0, $limit);
    }

    public function ofGroupBefore(Ulid $tenantId, Ulid $groupId, Ulid $before, int $limit): array
    {
        $members = array_filter($this->ofGroup($tenantId, $groupId), static fn(GroupMember $member): bool => $member->id()->toString() < $before->toString());

        return array_slice(array_reverse($members), 0, $limit);
    }

    public function remove(GroupMember $member): void
    {
        $this->members = array_values(array_filter($this->members, static fn(GroupMember $kept): bool => $kept !== $member));
    }

    public function removeAll(Ulid $tenantId, Ulid $groupId): void
    {
        $removed = $this->ofGroup($tenantId, $groupId);
        $this->members = array_values(array_filter($this->members, static fn(GroupMember $member): bool => !in_array($member, $removed, true)));
    }

    /**
     * @return list<GroupMember>
     */
    #[CrossTenant(reason: 'A test reads every member it stored in memory.')]
    public function all(): array
    {
        return $this->members;
    }
}
