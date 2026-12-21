<?php

declare(strict_types=1);

namespace GardenManager\Platform\Tenancy\Membership;

use Symfony\Component\Uid\Ulid;

/**
 * Whether the principal of the current request is a member of a tenant, which TenantResolver asks for every
 * tenant-scoped request before anything reads the tenant's data. An implementation that cannot answer throws, which
 * refuses the request.
 */
interface TenantMembership
{
    public function admits(Ulid $tenantId): bool;

    /**
     * The permission on the tenant that admits a member, such as can_view_tenant, which a refusal names.
     */
    public function permission(): string;
}
