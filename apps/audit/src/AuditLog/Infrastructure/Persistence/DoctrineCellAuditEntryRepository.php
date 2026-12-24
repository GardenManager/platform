<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Infrastructure\Persistence;

use GardenManager\Audit\AuditLog\Domain\Entity\CellAuditEntry;
use GardenManager\Audit\AuditLog\Domain\Persistence\CellAuditEntryRepository;
use GardenManager\Audit\AuditLog\Domain\ValueObject\AuditEntryFilter;
use GardenManager\Audit\AuditLog\Domain\ValueObject\AuditEntryPosition;

final readonly class DoctrineCellAuditEntryRepository implements CellAuditEntryRepository
{
    public function __construct(
        private LogEntries $entries,
    ) {}

    public function add(CellAuditEntry $entry): bool
    {
        return $this->entries->append(null, $entry);
    }

    public function newestOlderThan(AuditEntryFilter $filter, ?AuditEntryPosition $position, int $limit): array
    {
        return $this->entries->newestOlderThan(CellAuditEntry::class, null, $filter, $position, $limit);
    }

    public function oldestNewerThan(AuditEntryFilter $filter, AuditEntryPosition $position, int $limit): array
    {
        return $this->entries->oldestNewerThan(CellAuditEntry::class, null, $filter, $position, $limit);
    }
}
