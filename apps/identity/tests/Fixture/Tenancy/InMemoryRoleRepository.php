<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Fixture\Tenancy;

use GardenManager\Identity\Tenancy\Domain\Entity\Role;
use GardenManager\Identity\Tenancy\Domain\Persistence\RoleRepository;
use GardenManager\Platform\Tenancy\Attribute\CrossTenant;
use LogicException;
use Symfony\Component\Uid\Ulid;

final class InMemoryRoleRepository implements RoleRepository
{
    /**
     * @var list<Role>
     */
    private array $roles = [];

    public function add(Role $role): void
    {
        $this->roles[] = $role;
    }

    public function find(Ulid $tenantId, Ulid $roleId): ?Role
    {
        return array_find($this->ofTenantForShare($tenantId), static fn(Role $role): bool => $role->id()->equals($roleId));
    }

    public function findForUpdate(Ulid $tenantId, Ulid $roleId): ?Role
    {
        return $this->find($tenantId, $roleId);
    }

    public function findForShare(Ulid $tenantId, Ulid $roleId): ?Role
    {
        return $this->find($tenantId, $roleId);
    }

    public function findNamed(Ulid $tenantId, string $name): ?Role
    {
        return array_find($this->ofTenantForShare($tenantId), static fn(Role $role): bool => $role->name() === $name);
    }

    public function ofTenantForShare(Ulid $tenantId): array
    {
        $roles = array_values(array_filter($this->roles, static fn(Role $role): bool => $role->tenantId()->equals($tenantId)));
        usort($roles, static fn(Role $a, Role $b): int => $a->id()->toString() <=> $b->id()->toString());

        return $roles;
    }

    public function ofTenantAfter(Ulid $tenantId, ?Ulid $after, int $limit, ?Ulid $unassignedToMembership = null, ?Ulid $unassignedToGroup = null): array
    {
        self::assertUnfiltered($unassignedToMembership, $unassignedToGroup);
        $roles = array_filter($this->ofTenantForShare($tenantId), static fn(Role $role): bool => null === $after || $role->id()->toString() > $after->toString());

        return array_slice(array_values($roles), 0, $limit);
    }

    public function ofTenantBefore(Ulid $tenantId, Ulid $before, int $limit, ?Ulid $unassignedToMembership = null, ?Ulid $unassignedToGroup = null): array
    {
        self::assertUnfiltered($unassignedToMembership, $unassignedToGroup);
        $roles = array_filter($this->ofTenantForShare($tenantId), static fn(Role $role): bool => $role->id()->toString() < $before->toString());

        return array_slice(array_reverse($roles), 0, $limit);
    }

    public function remove(Role $role): void
    {
        $this->roles = array_values(array_filter($this->roles, static fn(Role $kept): bool => $kept !== $role));
    }

    /**
     * @return list<Role>
     */
    #[CrossTenant(reason: 'A test reads every role it stored in memory.')]
    public function all(): array
    {
        return $this->roles;
    }

    private static function assertUnfiltered(?Ulid ...$assignees): void
    {
        if ([] !== array_filter($assignees)) {
            throw new LogicException('The roles in memory know no assignments.');
        }
    }
}
