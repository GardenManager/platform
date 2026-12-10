<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Authorization;

/**
 * Allows only what was granted to it; for tests. The container refuses it in the prod environment.
 */
final class InMemoryPermissionChecker implements PermissionChecker
{
    /** @var list<array{Principal, string, ObjectReference}> */
    private array $grants = [];

    public function grant(Principal $principal, string $permission, ObjectReference $object): void
    {
        $this->grants[] = [$principal, $permission, $object];
    }

    public function isGranted(Principal $principal, string $permission, ObjectReference $object): bool
    {
        foreach ($this->grants as [$grantedTo, $granted, $on]) {
            if ($granted === $permission && $grantedTo->equals($principal) && $on->equals($object)) {
                return true;
            }
        }

        return false;
    }
}
