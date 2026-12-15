<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Domain\Enum;

/**
 * What a command did to the resource of an audit entry.
 */
enum AuditAction: string
{
    case Create = 'create';
    case Update = 'update';
    case Delete = 'delete';
}
