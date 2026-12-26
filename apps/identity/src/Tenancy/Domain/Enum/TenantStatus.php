<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\Enum;

/**
 * The lifecycle of a tenant: provisioning until it is ready, or failed when that ended without a tenant to use, which an
 * operator may start again; then active, suspended for a while or being deleted, which only its workflow ends.
 */
enum TenantStatus: string
{
    case Provisioning = 'provisioning';
    case Failed = 'failed';
    case Active = 'active';
    case Suspended = 'suspended';
    case Deleting = 'deleting';

    /**
     * Whether the memberships, groups and roles of the tenant give their users access to it.
     */
    public function grantsAccess(): bool
    {
        return match ($this) {
            self::Provisioning, self::Active => true,
            self::Failed, self::Suspended, self::Deleting => false,
        };
    }

    public function canTransitionTo(self $target): bool
    {
        return in_array($target, match ($this) {
            self::Provisioning => [self::Active, self::Failed, self::Deleting],
            self::Failed => [self::Provisioning, self::Deleting],
            self::Active => [self::Suspended, self::Deleting],
            self::Suspended => [self::Active, self::Deleting],
            self::Deleting => [],
        }, true);
    }
}
