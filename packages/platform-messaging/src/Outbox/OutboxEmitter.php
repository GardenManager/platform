<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Outbox;

use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use GardenManager\Platform\Tenancy\TenantContext;
use LogicException;
use Symfony\Component\Uid\Ulid;

/**
 * Stores the events of a command in the outbox of its service, in the transaction of the command, as the JSON that the
 * relay publishes unchanged; an event longer than the limit fails the command with EventTooLarge.
 */
final readonly class OutboxEmitter
{
    public const int DEFAULT_MAX_EVENT_BYTES = 262144;

    public function __construct(
        private Connection $connection,
        private CommandScope $commands,
        private TenantContext $tenants,
        private EventEncoder $encoder,
    ) {}

    /**
     * Emits an event of the tenant of the TenantContext.
     *
     * @param array<string, mixed> $data nested objects as associative arrays or stdClass, an empty one as stdClass only
     */
    public function emit(string $type, Ulid $aggregateId, int $aggregateVersion, array $data): Ulid
    {
        return $this->write(fn(): Ulid => $this->tenants->tenantId(), $type, $aggregateId, $aggregateVersion, $data);
    }

    /**
     * Emits an event of the tenant $tenantId, also from outside any tenant, as the command that creates the tenant does;
     * inside a tenant only an event of that tenant.
     *
     * @param array<string, mixed> $data nested objects as associative arrays or stdClass, an empty one as stdClass only
     */
    public function emitIn(Ulid $tenantId, string $type, Ulid $aggregateId, int $aggregateVersion, array $data): Ulid
    {
        return $this->write(function () use ($tenantId): Ulid {
            $current = $this->tenants->current();
            if (null !== $current && !$current->equals($tenantId)) {
                throw new LogicException(sprintf('An event of the tenant %s cannot be emitted inside the tenant %s.', $tenantId, $current));
            }

            return $tenantId;
        }, $type, $aggregateId, $aggregateVersion, $data);
    }

    /**
     * Emits a fact of the cell, which belongs to no tenant, from outside every tenant.
     *
     * @param array<string, mixed> $data nested objects as associative arrays or stdClass, an empty one as stdClass only
     */
    public function emitWithoutTenant(string $type, Ulid $aggregateId, int $aggregateVersion, array $data): Ulid
    {
        return $this->write(function (): null {
            $current = $this->tenants->current();
            if (null !== $current) {
                throw new LogicException(sprintf('A fact of the cell cannot be emitted inside the tenant %s.', $current));
            }

            return null;
        }, $type, $aggregateId, $aggregateVersion, $data);
    }

    /**
     * @param Closure(): ?Ulid     $tenantOf
     * @param array<string, mixed> $data
     */
    private function write(Closure $tenantOf, string $type, Ulid $aggregateId, int $aggregateVersion, array $data): Ulid
    {
        $actor = $this->commands->actor();
        $tenant = $tenantOf();
        $event = $this->encoder->encode($actor, $tenant, $type, $aggregateId, $aggregateVersion, $data);
        $this->connection->insert('outbox', [
            'tenant_id' => $event->tenantId?->toRfc4122(),
            'id' => $event->id->toRfc4122(),
            'aggregatetype' => $event->aggregateType,
            'aggregateid' => $event->key(),
            'aggregate_version' => $event->aggregateVersion,
            'type' => $event->type,
            'topic' => $event->topic,
            'payload' => $event->payload,
            'traceparent' => $event->traceparent,
            'created_at' => $event->createdAt,
        ], ['created_at' => Types::DATETIMETZ_IMMUTABLE]);

        return $event->id;
    }
}
