<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Infrastructure\Persistence;

use Doctrine\ORM\EntityManagerInterface;
use GardenManager\Audit\AuditLog\Domain\Entity\AuditEntry;
use GardenManager\Audit\AuditLog\Domain\Persistence\AuditEntryRepository;

final readonly class DoctrineAuditEntryRepository implements AuditEntryRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {}

    public function add(AuditEntry $entry): void
    {
        $this->entityManager->persist($entry);
    }
}
