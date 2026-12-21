<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Tests\Fixture;

use GardenManager\Platform\Cqrs\Authorization\ObjectReference;
use GardenManager\Platform\Cqrs\Authorization\PermissionChecker;
use GardenManager\Platform\Cqrs\Authorization\Principal;

/**
 * Allows only what a test granted it, and records every check with its access change mark.
 */
final class GrantingChecker implements PermissionChecker
{
    /** @var list<array{Principal, string, ObjectReference}> */
    private array $grants = [];

    /** @var list<array{permission: string, object: string, accessChange: bool}> */
    public array $checks = [];

    public function grant(Principal $principal, string $permission, ObjectReference $object): void
    {
        $this->grants[] = [$principal, $permission, $object];
    }

    public function isGranted(Principal $principal, string $permission, ObjectReference $object, bool $accessChange): bool
    {
        $this->checks[] = ['permission' => $permission, 'object' => (string) $object, 'accessChange' => $accessChange];
        foreach ($this->grants as [$grantedTo, $granted, $on]) {
            if ($granted === $permission && $grantedTo->equals($principal) && $on->equals($object)) {
                return true;
            }
        }

        return false;
    }
}
