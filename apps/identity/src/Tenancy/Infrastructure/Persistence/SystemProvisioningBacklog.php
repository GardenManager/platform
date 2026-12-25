<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Persistence;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Types\Types;
use GardenManager\Identity\Tenancy\Domain\Enum\TenantStatus;
use GardenManager\Platform\Persistence\System\SystemConnection;

/**
 * The tenants that are not provisioned yet or whose provisioning failed, counted across tenants on the system connection.
 */
final readonly class SystemProvisioningBacklog
{
    public function __construct(private SystemConnection $connection) {}

    /**
     * @return array{provisioningSince: DateTimeImmutable|null, failed: int} since when the tenant whose run began first
     *                                                                       is provisioning, and the number of the failed ones
     */
    public function read(): array
    {
        $rows = $this->connection->createQueryBuilder()
            ->select('status', 'count(*) AS tenants', 'min(run_started_at) AS since')
            ->from('tenant')
            ->where('status IN (:statuses)')
            ->groupBy('status')
            ->setParameter('statuses', [TenantStatus::Provisioning->value, TenantStatus::Failed->value], ArrayParameterType::STRING)
            ->executeQuery()
            ->fetchAllAssociativeIndexed();
        $since = $this->connection->convertToPHPValue($rows[TenantStatus::Provisioning->value]['since'] ?? null, Types::DATETIMETZ_IMMUTABLE);
        $failed = $rows[TenantStatus::Failed->value]['tenants'] ?? 0;

        return ['provisioningSince' => $since instanceof DateTimeImmutable ? $since : null, 'failed' => is_int($failed) ? $failed : 0];
    }
}
