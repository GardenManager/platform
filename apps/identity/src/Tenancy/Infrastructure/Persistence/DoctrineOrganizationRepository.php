<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Persistence;

use Doctrine\ORM\EntityManagerInterface;
use GardenManager\Identity\Tenancy\Domain\Entity\Organization;
use GardenManager\Identity\Tenancy\Domain\Persistence\OrganizationRepository;
use Symfony\Component\Uid\Ulid;

final readonly class DoctrineOrganizationRepository implements OrganizationRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {}

    public function add(Organization $organization): void
    {
        $this->entityManager->persist($organization);
    }

    public function find(Ulid $organizationId): ?Organization
    {
        return $this->entityManager->find(Organization::class, $organizationId);
    }
}
