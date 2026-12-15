<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Consumer;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Types\Types;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Uid\Ulid;

/**
 * The inbox table on the tenant connection, under the policy of the tenant of the transaction, or of no tenant.
 */
final readonly class DbalInboxRepository implements InboxRepository
{
    public function __construct(
        private Connection $connection,
        private ClockInterface $clock,
    ) {}

    public function claim(Ulid $tenantId, Ulid $eventId, string $type): bool
    {
        return $this->insert($tenantId, $eventId, $type);
    }

    public function claimTenantLess(Ulid $eventId, string $type): bool
    {
        return $this->insert(null, $eventId, $type);
    }

    private function insert(?Ulid $tenantId, Ulid $eventId, string $type): bool
    {
        $query = $this->connection->createQueryBuilder()
            ->insert('inbox')
            ->values(['tenant_id' => ':tenant', 'id' => ':id', 'type' => ':type', 'processed_at' => ':now'])
            ->setParameter('tenant', $tenantId?->toRfc4122())
            ->setParameter('id', $eventId->toRfc4122())
            ->setParameter('type', $type)
            ->setParameter('now', $this->clock->now(), Types::DATETIMETZ_IMMUTABLE);
        try {
            // A savepoint keeps the tenant transaction usable after the unique violation.
            $this->connection->transactional(static fn(): int|string => $query->executeStatement());
        } catch (UniqueConstraintViolationException) {
            return false;
        }

        return true;
    }
}
