<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Persistence;

use Doctrine\ORM\EntityManagerInterface;
use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use GardenManager\Identity\Tenancy\Domain\Persistence\TenantRepository;
use Symfony\Component\Uid\Ulid;

final readonly class DoctrineTenantRepository implements TenantRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {}

    public function add(Tenant $tenant): void
    {
        $this->entityManager->persist($tenant);
    }

    public function find(Ulid $tenantId): ?Tenant
    {
        return $this->entityManager->find(Tenant::class, $tenantId);
    }
}
