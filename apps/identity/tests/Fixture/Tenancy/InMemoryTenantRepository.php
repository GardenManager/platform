<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Fixture\Tenancy;

use GardenManager\Identity\Tenancy\Domain\Entity\OrganizationAdmin;
use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use GardenManager\Identity\Tenancy\Domain\Enum\TenantAccess;
use GardenManager\Identity\Tenancy\Domain\Persistence\TenantRepository;
use GardenManager\Identity\Tenancy\Domain\ValueObject\AccessibleTenant;
use GardenManager\Platform\Tenancy\Attribute\CrossTenant;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * The tenants in memory, of whose users the memberships and the admins of their organizations tell.
 */
final class InMemoryTenantRepository implements TenantRepository
{
    /**
     * @var array<string, Tenant>
     */
    private array $tenants = [];

    public function __construct(
        private readonly InMemoryMembershipRepository $memberships = new InMemoryMembershipRepository(),
        private readonly InMemoryOrganizationAdminRepository $admins = new InMemoryOrganizationAdminRepository(),
    ) {}

    public function add(Tenant $tenant): void
    {
        $this->tenants[$tenant->tenantId()->toString()] = $tenant;
    }

    public function remove(Tenant $tenant): void
    {
        unset($this->tenants[$tenant->tenantId()->toString()]);
    }

    public function find(Ulid $tenantId): ?Tenant
    {
        return $this->tenants[$tenantId->toString()] ?? null;
    }

    public function findForShare(Ulid $tenantId): ?Tenant
    {
        return $this->find($tenantId);
    }

    public function findForUpdate(Ulid $tenantId): ?Tenant
    {
        return $this->find($tenantId);
    }

    public function accessibleAfter(Uuid $userId, ?Ulid $after, int $limit): array
    {
        $tenants = array_filter($this->accessible($userId), static fn(AccessibleTenant $accessible): bool => null === $after || $accessible->tenant->tenantId()->toString() > $after->toString());

        return array_slice(array_values($tenants), 0, $limit);
    }

    public function accessibleBefore(Uuid $userId, Ulid $before, int $limit): array
    {
        $tenants = array_filter($this->accessible($userId), static fn(AccessibleTenant $accessible): bool => $accessible->tenant->tenantId()->toString() < $before->toString());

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
     * @return list<AccessibleTenant> in ascending order of their ids
     */
    private function accessible(Uuid $userId): array
    {
        $ofMember = array_flip($this->memberships->tenantsOf($userId));
        $administered = array_map(
            static fn(OrganizationAdmin $admin): string => $admin->organizationId()->toString(),
            array_values(array_filter($this->admins->all(), static fn(OrganizationAdmin $admin): bool => $admin->userId()->equals($userId))),
        );
        $tenants = [];
        foreach ($this->tenants as $id => $tenant) {
            if (isset($ofMember[$id])) {
                $tenants[] = new AccessibleTenant($tenant, TenantAccess::Member);
            } elseif (in_array($tenant->organizationId()->toString(), $administered, true)) {
                $tenants[] = new AccessibleTenant($tenant, TenantAccess::OrganizationAdmin);
            }
        }
        usort($tenants, static fn(AccessibleTenant $a, AccessibleTenant $b): int => $a->tenant->tenantId()->toString() <=> $b->tenant->tenantId()->toString());

        return $tenants;
    }
}
