<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Application\View;

/**
 * How a member holds a permission: `member`, `owner`, `organization-admin`, or `role` with the role that gives it.
 */
final readonly class PermissionSource
{
    public const string ORGANIZATION_ADMIN = 'organization-admin';

    public function __construct(
        public string $type,
        public ?HeldRole $role = null,
    ) {}
}
