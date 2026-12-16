<?php

declare(strict_types=1);

namespace GardenManager\Audit\Tests\Fixture\AuditLog;

use GardenManager\Audit\AuditLog\Domain\Entity\AuditPartitionChange;
use GardenManager\Audit\AuditLog\Domain\Persistence\AuditPartitionRepository;
use GardenManager\Audit\AuditLog\Domain\ValueObject\PartitionMonth;

/**
 * Partitions in memory that remember what was asked of them.
 */
final class InMemoryAuditPartitions implements AuditPartitionRepository
{
    /**
     * @var list<string>
     */
    public array $calls = [];
    /**
     * @var list<AuditPartitionChange>
     */
    public array $changes = [];

    /**
     * @param list<PartitionMonth> $months
     */
    public function __construct(
        private array $months = [],
    ) {}

    public function mayChangePartitions(): bool
    {
        return true;
    }

    public function months(): array
    {
        return $this->months;
    }

    public function lockPartitions(): void
    {
        $this->calls[] = 'lock';
    }

    public function create(PartitionMonth $month): void
    {
        $this->calls[] = 'create ' . $month->partitionName();
        $this->months[] = $month;
    }

    public function drop(PartitionMonth $month): void
    {
        $this->calls[] = 'drop ' . $month->partitionName();
        $this->months = array_values(array_filter($this->months, static fn(PartitionMonth $kept): bool => !$kept->equals($month)));
    }

    public function record(AuditPartitionChange $change): void
    {
        $this->changes[] = $change;
    }
}
