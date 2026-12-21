<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Authorization;

interface PermissionChecker
{
    /**
     * Whether $principal holds $permission on $object. $accessChange asks for an answer that guards a change of
     * identity or permissions, which no cache may give. A checker that cannot answer throws, which denies.
     */
    public function isGranted(Principal $principal, string $permission, ObjectReference $object, bool $accessChange): bool;
}
