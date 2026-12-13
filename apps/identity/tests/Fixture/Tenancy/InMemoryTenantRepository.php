<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Fixture\Tenancy;

use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use GardenManager\Identity\Tenancy\Domain\Persistence\TenantRepository;
use GardenManager\Platform\Tenancy\Attribute\CrossTenant;
use Symfony\Component\Uid\Ulid;

final class InMemoryTenantRepository implements TenantRepository
{
    /**
     * @var array<string, Tenant>
     */
    private array $tenants = [];

    public function add(Tenant $tenant): void
    {
        $this->tenants[$tenant->tenantId()->toString()] = $tenant;
    }

    public function find(Ulid $tenantId): ?Tenant
    {
        return $this->tenants[$tenantId->toString()] ?? null;
    }

    /**
     * @return list<Tenant>
     */
    #[CrossTenant(reason: 'A test reads every tenant it stored in memory.')]
    public function all(): array
    {
        return array_values($this->tenants);
    }
}
