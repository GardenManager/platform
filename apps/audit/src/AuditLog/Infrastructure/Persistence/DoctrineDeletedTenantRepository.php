<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Infrastructure\Persistence;

use Doctrine\ORM\EntityManagerInterface;
use GardenManager\Audit\AuditLog\Domain\Entity\DeletedTenant;
use GardenManager\Audit\AuditLog\Domain\Persistence\DeletedTenantRepository;
use Symfony\Component\Uid\Ulid;

final readonly class DoctrineDeletedTenantRepository implements DeletedTenantRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {}

    public function add(DeletedTenant $tenant): void
    {
        $this->entityManager->persist($tenant);
    }

    public function find(Ulid $tenantId): ?DeletedTenant
    {
        return $this->entityManager->getRepository(DeletedTenant::class)->findOneBy(['tenantId' => $tenantId]);
    }
}
