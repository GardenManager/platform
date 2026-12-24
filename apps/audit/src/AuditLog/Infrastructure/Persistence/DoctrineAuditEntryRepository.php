<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Infrastructure\Persistence;

use GardenManager\Audit\AuditLog\Domain\Entity\AuditEntry;
use GardenManager\Audit\AuditLog\Domain\Persistence\AuditEntryRepository;
use GardenManager\Audit\AuditLog\Domain\ValueObject\AuditEntryFilter;
use GardenManager\Audit\AuditLog\Domain\ValueObject\AuditEntryPosition;
use Symfony\Component\Uid\Ulid;

final readonly class DoctrineAuditEntryRepository implements AuditEntryRepository
{
    public function __construct(
        private LogEntries $entries,
    ) {}

    public function add(AuditEntry $entry): bool
    {
        return $this->entries->append($entry->tenantId(), $entry);
    }

    public function newestOlderThan(Ulid $tenantId, AuditEntryFilter $filter, ?AuditEntryPosition $position, int $limit): array
    {
        return $this->entries->newestOlderThan(AuditEntry::class, $tenantId, $filter, $position, $limit);
    }

    public function oldestNewerThan(Ulid $tenantId, AuditEntryFilter $filter, AuditEntryPosition $position, int $limit): array
    {
        return $this->entries->oldestNewerThan(AuditEntry::class, $tenantId, $filter, $position, $limit);
    }
}
