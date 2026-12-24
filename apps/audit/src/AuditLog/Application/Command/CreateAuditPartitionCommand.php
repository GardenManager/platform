<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Application\Command;

use GardenManager\Audit\AuditLog\Domain\Enum\PartitionedLog;
use GardenManager\Audit\AuditLog\Domain\ValueObject\PartitionMonth;
use GardenManager\Platform\Cqrs\Attribute\NoPermissionRequired;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Command;

/**
 * Creates the partition of a month of an audit log unless it exists.
 */
#[NoPermissionRequired(reason: 'Only the partition job dispatches it, and only the owner role of the audit log, which its connection holds, may change the partitions.')]
final readonly class CreateAuditPartitionCommand implements Command
{
    public function __construct(
        public Principal $principal,
        public PartitionedLog $log,
        public PartitionMonth $month,
    ) {}
}
