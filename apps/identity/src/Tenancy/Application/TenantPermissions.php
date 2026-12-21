<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application;

use GardenManager\Platform\Cqrs\Authorization\Principal;
use Symfony\Component\Uid\Ulid;

/**
 * The permissions that a principal holds on a tenant, as the authorization model answers them.
 */
interface TenantPermissions
{
    /**
     * Which of the permissions, relations of `tenant`, the principal holds on the tenant, in one call of the
     * authorization store; a call that fails denies them all and throws.
     *
     * @param list<non-empty-string> $permissions
     *
     * @return list<non-empty-string> in the order of $permissions
     */
    public function held(Principal $principal, Ulid $tenantId, array $permissions): array;
}
