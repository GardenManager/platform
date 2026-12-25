<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Fixture\Tenancy;

use GardenManager\Identity\Tenancy\Domain\Entity\Group;
use GardenManager\Identity\Tenancy\Domain\Persistence\GroupRepository;
use GardenManager\Platform\Tenancy\Attribute\CrossTenant;
use LogicException;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

final class InMemoryGroupRepository implements GroupRepository
{
    /**
     * @var list<Group>
     */
    private array $groups = [];

    public function add(Group $group): void
    {
        $this->groups[] = $group;
    }

    public function find(Ulid $tenantId, Ulid $groupId): ?Group
    {
        return array_find($this->ofTenant($tenantId), static fn(Group $group): bool => $group->id()->equals($groupId));
    }

    public function findForUpdate(Ulid $tenantId, Ulid $groupId): ?Group
    {
        return $this->find($tenantId, $groupId);
    }

    public function findForShare(Ulid $tenantId, Ulid $groupId): ?Group
    {
        return $this->find($tenantId, $groupId);
    }

    public function ofTenantForShare(Ulid $tenantId): array
    {
        return $this->ofTenant($tenantId);
    }

    public function findNamed(Ulid $tenantId, string $name): ?Group
    {
        return array_find($this->ofTenant($tenantId), static fn(Group $group): bool => $group->name() === $name);
    }

    public function ofUser(Ulid $tenantId, Uuid $userId): array
    {
        return $this->ofUserForUpdate($tenantId, $userId);
    }

    public function ofUserForUpdate(Ulid $tenantId, Uuid $userId): array
    {
        throw new LogicException('The groups in memory know no members.');
    }

    public function ofTenantAfter(Ulid $tenantId, ?Ulid $after, int $limit, ?Ulid $withoutRole = null): array
    {
        $groups = array_filter($this->listed($tenantId, $withoutRole), static fn(Group $group): bool => null === $after || $group->id()->toString() > $after->toString());

        return array_slice(array_values($groups), 0, $limit);
    }

    public function ofTenantBefore(Ulid $tenantId, Ulid $before, int $limit, ?Ulid $withoutRole = null): array
    {
        $groups = array_filter($this->listed($tenantId, $withoutRole), static fn(Group $group): bool => $group->id()->toString() < $before->toString());

        return array_slice(array_reverse($groups), 0, $limit);
    }

    public function remove(Group $group): void
    {
        $this->groups = array_values(array_filter($this->groups, static fn(Group $kept): bool => $kept !== $group));
    }

    /**
     * @return list<Group>
     */
    #[CrossTenant(reason: 'A test reads every group it stored in memory.')]
    public function all(): array
    {
        return $this->groups;
    }

    /**
     * @return list<Group> in the order of their ids
     */
    private function ofTenant(Ulid $tenantId): array
    {
        $groups = array_values(array_filter($this->groups, static fn(Group $group): bool => $group->tenantId()->equals($tenantId)));
        usort($groups, static fn(Group $a, Group $b): int => $a->id()->toString() <=> $b->id()->toString());

        return $groups;
    }

    /**
     * @return list<Group> in the order of their ids
     */
    private function listed(Ulid $tenantId, ?Ulid $withoutRole): array
    {
        return null === $withoutRole ? $this->ofTenant($tenantId) : throw new LogicException('The groups in memory know no roles.');
    }
}
