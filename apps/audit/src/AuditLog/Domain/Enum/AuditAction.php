<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Domain\Enum;

/**
 * What happened to the resource of an audit entry: a command created, changed or deleted it, a request on it was
 * denied, a command granted or revoked a relation on it, a request read it, provably or best effort, the user it is
 * signed in or out, or a user entered the tenant it is.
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
    case Login = 'login';
    case Logout = 'logout';
    case TenantSwitch = 'tenant-switch';

    public function kind(): AuditKind
    {
        return match ($this) {
            self::SensitiveRead, self::Read => AuditKind::Read,
            self::Login, self::Logout, self::TenantSwitch => AuditKind::Authentication,
            self::Create, self::Update, self::Delete, self::AccessDenied, self::Grant, self::Revoke => AuditKind::Change,
        };
    }
}
