<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\View;

/**
 * How a member holds a permission: by the membership of the tenant, as an owner of it, as an admin of its organization,
 * or by a role, which $role names.
 */
final readonly class PermissionSourceView
{
    public const string MEMBER = 'member';
    public const string OWNER = 'owner';
    public const string ORGANIZATION_ADMIN = 'organization-admin';
    public const string ROLE = 'role';

    public function __construct(
        public string $type,
        public ?HeldRoleView $role = null,
    ) {}
}
