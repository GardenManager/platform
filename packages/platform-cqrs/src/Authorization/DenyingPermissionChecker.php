<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Authorization;

/**
 * Denies every permission: the checker of an application whose real checker does not exist yet.
 */
final readonly class DenyingPermissionChecker implements PermissionChecker
{
    public function isGranted(Principal $principal, string $permission, ObjectReference $object): bool
    {
        return false;
    }
}
