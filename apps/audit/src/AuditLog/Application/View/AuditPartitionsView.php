<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Application\View;

use GardenManager\Audit\AuditLog\Domain\ValueObject\PartitionMonth;

final readonly class AuditPartitionsView
{
    /**
     * @param list<PartitionMonth> $months the months that have a partition, in their order
     * @param bool                 $mayChange whether the connection may create and drop partitions
     */
    public function __construct(
        public array $months,
        public bool $mayChange,
    ) {}
}
