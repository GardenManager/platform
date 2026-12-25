<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Infrastructure\Persistence;

use DateInterval;
use Doctrine\DBAL\Types\Types;
use GardenManager\Platform\Persistence\System\SystemConnection;
use Psr\Clock\ClockInterface;

/**
 * The deleted tenants whose audit log the retention dropped, read across tenants on the system connection.
 */
final readonly class SystemDeletedTenants
{
    /**
     * An entry may arrive after the deletion, for as long as Kafka keeps its event or its dead letter.
     */
    private const string ARRIVAL = 'P30D';

    public function __construct(
        private SystemConnection $connection,
        private ClockInterface $clock,
    ) {}

    /**
     * @return int how many it forgot
     */
    public function forgetWithoutEntries(): int
    {
        $entry = $this->connection->createQueryBuilder()->select('1')->from('audit_entry', 'e')->where('e.tenant_id = deleted_tenant.tenant_id')->getSQL();

        return (int) $this->connection->createQueryBuilder()
            ->delete('deleted_tenant')
            ->where('deleted_at <= :before')
            ->andWhere(sprintf('NOT EXISTS (%s)', $entry))
            ->setParameter('before', $this->clock->now()->sub(new DateInterval(self::ARRIVAL)), Types::DATETIMETZ_IMMUTABLE)
            ->executeStatement();
    }
}
