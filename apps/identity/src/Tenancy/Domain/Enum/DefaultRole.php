<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\Enum;

/**
 * The roles that every tenant has from its creation, and the permissions they hold. A tenant can neither change nor
 * delete them, and its rows store no permission of them, so a change here reaches every tenant.
 */
enum DefaultRole: string
{
    case Administrator = 'administrator';
    case Auditor = 'auditor';

    /**
     * @return list<RolePermission>
     */
    public function permissions(): array
    {
        return match ($this) {
            self::Administrator => RolePermission::cases(),
            self::Auditor => [RolePermission::ViewAuditLog],
        };
    }
}
