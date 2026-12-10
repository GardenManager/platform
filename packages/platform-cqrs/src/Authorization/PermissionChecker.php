<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Authorization;

interface PermissionChecker
{
    public function isGranted(Principal $principal, string $permission, ObjectReference $object): bool;
}
