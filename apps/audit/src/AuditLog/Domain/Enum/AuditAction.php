<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Domain\Enum;

/**
 * What happened to the resource of an audit entry: a command created, changed or deleted it, a request on it was
 * denied, or a command granted or revoked a relation on it.
 */
enum AuditAction: string
{
    case Create = 'create';
    case Update = 'update';
    case Delete = 'delete';
    case AccessDenied = 'access-denied';
    case Grant = 'grant';
    case Revoke = 'revoke';
}
