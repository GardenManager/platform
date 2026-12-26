<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Persistence;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Types\Types;
use GardenManager\Identity\Tenancy\Domain\Enum\TenantStatus;
use GardenManager\Platform\Persistence\System\SystemConnection;

/**
 * The tenants whose suspension, resumption or deletion did not end, read across tenants on the system connection.
 */
final readonly class SystemRunBacklog
{
    public function __construct(
        private SystemConnection $connection,
    ) {}

    /**
     * @return array{suspension: DateTimeImmutable|null, resumption: DateTimeImmutable|null, deletion: DateTimeImmutable|null}
     *         since when the run of each kind that began first is at work
     */
    public function read(): array
    {
        $rows = $this->connection->createQueryBuilder()
            ->select('status', 'min(run_started_at) AS since')
            ->from('tenant')
            ->where('run_ended_at IS NULL')
            ->andWhere('status IN (:statuses)')
            ->groupBy('status')
            ->setParameter('statuses', [TenantStatus::Suspended->value, TenantStatus::Active->value, TenantStatus::Deleting->value], ArrayParameterType::STRING)
            ->executeQuery()
            ->fetchAllKeyValue();

        return [
            'suspension' => $this->time($rows[TenantStatus::Suspended->value] ?? null),
            'resumption' => $this->time($rows[TenantStatus::Active->value] ?? null),
            'deletion' => $this->time($rows[TenantStatus::Deleting->value] ?? null),
        ];
    }

    private function time(mixed $value): ?DateTimeImmutable
    {
        $time = $this->connection->convertToPHPValue($value, Types::DATETIMETZ_IMMUTABLE);

        return $time instanceof DateTimeImmutable ? $time : null;
    }
}
