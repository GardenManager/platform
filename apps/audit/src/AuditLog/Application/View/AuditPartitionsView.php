<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Application\View;

use GardenManager\Audit\AuditLog\Domain\Enum\PartitionedLog;
use GardenManager\Audit\AuditLog\Domain\ValueObject\PartitionMonth;

final readonly class AuditPartitionsView
{
    /**
     * @param list<PartitionMonth> $tenants the months that have a partition of the log of the tenants, in their order
     * @param list<PartitionMonth> $cell    those of the log of the cell
     * @param bool                 $mayChange whether the connection may create and drop partitions
     */
    public function __construct(
        public array $tenants,
        public array $cell,
        public bool $mayChange,
    ) {}

    /**
     * @return list<PartitionMonth>
     */
    public function months(PartitionedLog $log): array
    {
        return match ($log) {
            PartitionedLog::Tenants => $this->tenants,
            PartitionedLog::Cell => $this->cell,
        };
    }
}
