<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Authorization;

/**
 * The checker of an application none of whose messages requires a permission: nobody holds any.
 */
final readonly class NoPermissions implements PermissionChecker
{
    public function isGranted(Principal $principal, string $permission, ObjectReference $object, bool $accessChange): bool
    {
        return false;
    }
}
