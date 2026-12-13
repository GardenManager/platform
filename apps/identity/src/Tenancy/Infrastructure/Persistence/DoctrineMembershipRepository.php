<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Persistence;

use Doctrine\ORM\EntityManagerInterface;
use GardenManager\Identity\Tenancy\Domain\Entity\Membership;
use GardenManager\Identity\Tenancy\Domain\Persistence\MembershipRepository;

final readonly class DoctrineMembershipRepository implements MembershipRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {}

    public function add(Membership $membership): void
    {
        $this->entityManager->persist($membership);
    }
}
