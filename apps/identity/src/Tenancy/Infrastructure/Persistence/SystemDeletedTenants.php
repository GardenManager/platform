<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Persistence;

use GardenManager\Platform\Persistence\System\SystemConnection;

/**
 * What the infrastructure tables keep of tenants that are gone: the consumed events, the recorded activities and the
 * starts of workflows, which the app role may not delete and to which the deletion of a tenant itself adds.
 */
final readonly class SystemDeletedTenants
{
    private const array TABLES = ['inbox', 'activity_execution', 'workflow_start'];

    public function __construct(
        private SystemConnection $connection,
    ) {}

    /**
     * @return int how many rows it deleted
     */
    public function purge(): int
    {
        $purged = 0;
        foreach (self::TABLES as $table) {
            $tenant = $this->connection->createQueryBuilder()->select('1')->from('tenant', 't')->where(sprintf('t.tenant_id = %s.tenant_id', $table))->getSQL();
            $purged += (int) $this->connection->createQueryBuilder()
                ->delete($table)
                ->where('tenant_id IS NOT NULL')
                ->andWhere(sprintf('NOT EXISTS (%s)', $tenant))
                ->executeStatement();
        }

        return $purged;
    }
}
