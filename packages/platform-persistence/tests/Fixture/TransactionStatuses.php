<?php

declare(strict_types=1);

namespace GardenManager\Platform\Persistence\Tests\Fixture;

use Doctrine\DBAL\Connection;
use GardenManager\Platform\Tenancy\Status\TenantStatus;
use GardenManager\Platform\Tenancy\Status\TenantStatuses;
use Symfony\Component\Uid\Ulid;

/**
 * Takes every tenant for active and records, for each question, whether the tenant connection was in a transaction.
 */
final class TransactionStatuses implements TenantStatuses
{
    /**
     * @var list<array{string, bool}>
     */
    public array $asked = [];

    public function __construct(
        private readonly Connection $connection,
    ) {}

    public function status(Ulid $tenantId): TenantStatus
    {
        $this->asked[] = [$tenantId->toString(), $this->connection->isTransactionActive()];

        return TenantStatus::Active;
    }
}
