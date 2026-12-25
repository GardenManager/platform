<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application;

/**
 * The permissions of a tenant that a principal may hold, every `can_*` relation of `tenant` in the model of
 * contracts/authz, the modules of other services included, which GetMyPermissionsQuery answers.
 */
final class TenantPermissionCatalog
{
    /** @var list<non-empty-string> */
    public const array PERMISSIONS = [
        'can_view_tenant',
        'can_view_members',
        'can_manage_tenant',
        'can_delete_tenant',
        'can_manage_members',
        'can_manage_groups',
        'can_manage_roles',
        'can_view_audit_log',
    ];
}
