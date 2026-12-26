<?php

declare(strict_types=1);

namespace GardenManager\Platform\Tenancy\Tests\Fixture;

use GardenManager\Platform\Tenancy\Status\MemberTenantStatuses;
use GardenManager\Platform\Tenancy\Status\TenantStatus;
use Symfony\Component\Uid\Ulid;

/**
 * Knows the principal of every request as a member of the tenants a test sets, with their statuses, and of no other.
 */
final class FixedMemberTenantStatuses implements MemberTenantStatuses
{
    /**
     * @var array<string, TenantStatus>
     */
    private array $statuses = [];

    public function set(Ulid $tenantId, TenantStatus $status): void
    {
        $this->statuses[$tenantId->toString()] = $status;
    }

    public function statusForMember(Ulid $tenantId): ?TenantStatus
    {
        return $this->statuses[$tenantId->toString()] ?? null;
    }
}
