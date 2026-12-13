<?php

declare(strict_types=1);

namespace GardenManager\Platform\Tenancy\Tests\Fixture;

use GardenManager\Platform\Tenancy\Status\TenantStatus;
use GardenManager\Platform\Tenancy\Status\TenantStatuses;
use Symfony\Component\Uid\Ulid;

/**
 * The statuses a test sets; every other tenant has the status given to the constructor.
 */
final class FixedTenantStatuses implements TenantStatuses
{
    /**
     * @var array<string, TenantStatus|null>
     */
    private array $statuses = [];

    public function __construct(
        private readonly ?TenantStatus $otherwise = null,
    ) {}

    public function set(Ulid $tenantId, ?TenantStatus $status): void
    {
        $this->statuses[$tenantId->toString()] = $status;
    }

    public function status(Ulid $tenantId): ?TenantStatus
    {
        return array_key_exists($tenantId->toString(), $this->statuses) ? $this->statuses[$tenantId->toString()] : $this->otherwise;
    }
}
