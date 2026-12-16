<?php

declare(strict_types=1);

namespace GardenManager\Platform\Tenancy\Status;

use Psr\Log\LoggerInterface;
use Symfony\Component\Uid\Ulid;

/**
 * The source of a service until it has one of its own: knows no tenant, or takes every tenant for active and logs
 * each answer where the deployment turned on $allActive, INTERIM_ALL_TENANTS_ACTIVE, as the thin chart of the first
 * slice does.
 */
final readonly class InterimTenantStatuses implements TenantStatuses
{
    public const string SETTING = 'INTERIM_ALL_TENANTS_ACTIVE';

    public function __construct(
        private bool $allActive,
        private LoggerInterface $logger,
    ) {}

    public function status(Ulid $tenantId): ?TenantStatus
    {
        if (!$this->allActive) {
            return null;
        }
        $this->logger->warning('The interim tenant statuses took tenant {tenant} for active.', ['tenant' => $tenantId->toString()]);

        return TenantStatus::Active;
    }
}
