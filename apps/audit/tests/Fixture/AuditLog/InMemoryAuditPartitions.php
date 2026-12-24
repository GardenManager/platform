<?php

declare(strict_types=1);

namespace GardenManager\Audit\Tests\Fixture\AuditLog;

use GardenManager\Audit\AuditLog\Domain\Entity\AuditPartitionChange;
use GardenManager\Audit\AuditLog\Domain\Enum\PartitionedLog;
use GardenManager\Audit\AuditLog\Domain\Persistence\AuditPartitionRepository;
use GardenManager\Audit\AuditLog\Domain\ValueObject\PartitionMonth;

/**
 * Partitions of both audit logs in memory that remember what was asked of them.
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
     * @param list<PartitionMonth> $months those of the log of the tenants
     * @param list<PartitionMonth> $cell
     */
    public function __construct(
        private array $months = [],
        private array $cell = [],
    ) {}

    public function mayChangePartitions(): bool
    {
        return true;
    }

    public function months(PartitionedLog $log): array
    {
        return PartitionedLog::Cell === $log ? $this->cell : $this->months;
    }

    public function lockPartitions(): void
    {
        $this->calls[] = 'lock';
    }

    public function create(PartitionedLog $log, PartitionMonth $month): void
    {
        $this->calls[] = 'create ' . $month->partitionName($log);
        $this->replace($log, [...$this->months($log), $month]);
    }

    public function drop(PartitionedLog $log, PartitionMonth $month): void
    {
        $this->calls[] = 'drop ' . $month->partitionName($log);
        $this->replace($log, array_values(array_filter($this->months($log), static fn(PartitionMonth $kept): bool => !$kept->equals($month))));
    }

    public function record(AuditPartitionChange $change): void
    {
        $this->changes[] = $change;
    }

    /**
     * @param list<PartitionMonth> $months
     */
    private function replace(PartitionedLog $log, array $months): void
    {
        if (PartitionedLog::Cell === $log) {
            $this->cell = $months;
        } else {
            $this->months = $months;
        }
    }
}
