<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Authorization;

use GardenManager\Identity\Tenancy\Application\TenantPermissions;
use GardenManager\Platform\Authz\Checker\OpenFgaPermissionChecker;
use GardenManager\Platform\Cqrs\Authorization\ObjectReference;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use Symfony\Component\Uid\Ulid;

/**
 * Asks OpenFGA through the permission checker, which answers from the checks of the request what it already asked,
 * such as the membership gate's, and the rest in one BatchCheck with the consistency of its policy.
 */
final readonly class OpenFgaTenantPermissions implements TenantPermissions
{
    public function __construct(
        private OpenFgaPermissionChecker $checker,
    ) {}

    public function held(Principal $principal, Ulid $tenantId, array $permissions): array
    {
        $held = $this->checker->held($principal, new ObjectReference('tenant', $tenantId), $permissions);

        return array_values(array_filter($permissions, static fn(string $permission): bool => in_array($permission, $held, true)));
    }
}
