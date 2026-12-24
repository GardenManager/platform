<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Domain\Enum;

/**
 * What happened to the resource of an audit entry: a command created, changed or deleted it, a request on it was
 * denied, a command granted or revoked a relation on it, or a request read it, provably or best effort.
 */
enum AuditAction: string
{
    case Create = 'create';
    case Update = 'update';
    case Delete = 'delete';
    case AccessDenied = 'access-denied';
    case Grant = 'grant';
    case Revoke = 'revoke';
    case SensitiveRead = 'sensitive-read';
    case Read = 'read';

    public function kind(): AuditKind
    {
        return match ($this) {
            self::SensitiveRead, self::Read => AuditKind::Read,
            default => AuditKind::Change,
        };
    }
}
