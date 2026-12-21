<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Fixture\Tenancy;

use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use GardenManager\Identity\Tenancy\Domain\Persistence\TenantRepository;
use GardenManager\Platform\Tenancy\Attribute\CrossTenant;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * The tenants in memory, of whose users the memberships tell.
 */
final class InMemoryTenantRepository implements TenantRepository
{
    /**
     * @var array<string, Tenant>
     */
    private array $tenants = [];

    public function __construct(
        private readonly InMemoryMembershipRepository $memberships = new InMemoryMembershipRepository(),
    ) {}

    public function add(Tenant $tenant): void
    {
        $this->tenants[$tenant->tenantId()->toString()] = $tenant;
    }

    public function find(Ulid $tenantId): ?Tenant
    {
        return $this->tenants[$tenantId->toString()] ?? null;
    }

    public function findForShare(Ulid $tenantId): ?Tenant
    {
        return $this->find($tenantId);
    }

    public function ofMemberAfter(Uuid $userId, ?Ulid $after, int $limit): array
    {
        $tenants = array_filter($this->ofMember($userId), static fn(Tenant $tenant): bool => null === $after || $tenant->tenantId()->toString() > $after->toString());

        return array_slice($tenants, 0, $limit);
    }

    public function ofMemberBefore(Uuid $userId, Ulid $before, int $limit): array
    {
        $tenants = array_filter($this->ofMember($userId), static fn(Tenant $tenant): bool => $tenant->tenantId()->toString() < $before->toString());

        return array_slice(array_reverse($tenants), 0, $limit);
    }

    /**
     * @return list<Tenant>
     */
    #[CrossTenant(reason: 'A test reads every tenant it stored in memory.')]
    public function all(): array
    {
        return array_values($this->tenants);
    }

    /**
     * @return list<Tenant> in ascending order of their ids
     */
    private function ofMember(Uuid $userId): array
    {
        $tenants = array_values(array_intersect_key($this->tenants, array_flip($this->memberships->tenantsOf($userId))));
        usort($tenants, static fn(Tenant $a, Tenant $b): int => $a->tenantId()->toString() <=> $b->tenantId()->toString());

        return $tenants;
    }
}
