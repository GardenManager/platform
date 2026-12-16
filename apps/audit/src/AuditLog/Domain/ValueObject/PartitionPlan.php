<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Domain\ValueObject;

/**
 * The partitions to create and to drop, each in the order of their months.
 */
final readonly class PartitionPlan
{
    /**
     * @param list<PartitionMonth> $create
     * @param list<PartitionMonth> $drop
     */
    public function __construct(
        public array $create,
        public array $drop,
    ) {}

    public function isEmpty(): bool
    {
        return [] === $this->create && [] === $this->drop;
    }
}
