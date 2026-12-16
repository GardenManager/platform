<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Domain\Enum;

enum PartitionAction: string
{
    case Create = 'create';
    case Drop = 'drop';
}
