<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\Enum;

/**
 * The permissions of a tenant that a role may hold, in the order of the catalog: every relation of `tenant` in the
 * model of contracts/authz that takes the assignees of a role.
 */
enum RolePermission: string
{
    case ManageMembers = 'can_manage_members';
    case ManageGroups = 'can_manage_groups';
    case ManageRoles = 'can_manage_roles';
    case ViewAuditLog = 'can_view_audit_log';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    /**
     * The permissions, each once, in the order of the catalog.
     *
     * @param list<self> $permissions
     *
     * @return list<self>
     */
    public static function ordered(array $permissions): array
    {
        return array_values(array_filter(self::cases(), static fn(self $permission): bool => in_array($permission, $permissions, true)));
    }
}
