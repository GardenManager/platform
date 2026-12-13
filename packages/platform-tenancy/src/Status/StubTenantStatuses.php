<?php

declare(strict_types=1);

namespace GardenManager\Platform\Tenancy\Status;

use Psr\Log\LoggerInterface;
use Symfony\Component\Uid\Ulid;

/**
 * Takes every tenant for active and logs each answer. The container refuses it outside the dev and test environments.
 */
final readonly class StubTenantStatuses implements TenantStatuses
{
    public function __construct(
        private LoggerInterface $logger,
    ) {}

    public function status(Ulid $tenantId): TenantStatus
    {
        $this->logger->warning('The stub tenant statuses took tenant {tenant} for active.', ['tenant' => $tenantId->toString()]);

        return TenantStatus::Active;
    }
}
