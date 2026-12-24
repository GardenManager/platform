<?php

declare(strict_types=1);

namespace GardenManager\Platform\Audit\Tests\Fixture;

use GardenManager\Platform\Cqrs\Authorization\ObjectReference;
use GardenManager\Platform\Cqrs\Authorization\PermissionChecker;
use GardenManager\Platform\Cqrs\Authorization\Principal;

final readonly class AllowingChecker implements PermissionChecker
{
    public function isGranted(Principal $principal, string $permission, ObjectReference $object, bool $accessChange): bool
    {
        return true;
    }
}
