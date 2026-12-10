<?php

declare(strict_types=1);

namespace GardenManager\Skeleton\Example\Infrastructure\Persistence;

use Doctrine\ORM\EntityManagerInterface;
use GardenManager\Skeleton\Example\Domain\Entity\Example;
use GardenManager\Skeleton\Example\Domain\Exception\ExampleNotFound;
use GardenManager\Skeleton\Example\Domain\Persistence\ExampleRepository;
use Symfony\Component\Uid\Ulid;

final readonly class DoctrineExampleRepository implements ExampleRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {}

    public function add(Example $example): void
    {
        $this->entityManager->persist($example);
    }

    public function get(Ulid $tenantId, Ulid $id): Example
    {
        return $this->entityManager->getRepository(Example::class)->findOneBy(['tenantId' => $tenantId, 'id' => $id])
            ?? throw ExampleNotFound::inTenant($tenantId, $id);
    }
}
