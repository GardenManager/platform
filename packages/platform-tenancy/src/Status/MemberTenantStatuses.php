<?php

declare(strict_types=1);

namespace GardenManager\Platform\Tenancy\Status;

use Symfony\Component\Uid\Ulid;

/**
 * The status of a tenant for the principal of the request whom the membership gate refused. A tenant that is suspended
 * gives nobody access, so the gate refuses its members too; an application that knows the members aliases this to its
 * source, and the gate then tells them why. Any other principal learns nothing.
 */
interface MemberTenantStatuses
{
    /**
     * The status of the tenant when the principal of the request belongs to it, or null for anybody else and for a tenant
     * that does not exist. It runs inside the tenant, outside a transaction.
     */
    public function statusForMember(Ulid $tenantId): ?TenantStatus;
}
