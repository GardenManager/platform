<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Outbox;

use Closure;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Authorization\PrincipalType;
use GardenManager\Platform\Messaging\Testing\EventContract;
use GardenManager\Platform\Tenancy\TenantContext;
use InvalidArgumentException;
use LogicException;
use stdClass;
use Symfony\Component\Uid\Ulid;

/**
 * Stores the events of a command in the outbox of its service, in the transaction of the command, as the JSON that the
 * relay publishes unchanged; an event longer than the limit fails the command with EventTooLarge.
 */
final readonly class OutboxEmitter
{
    public const int DEFAULT_MAX_EVENT_BYTES = 262144;

    /**
     * @param int $maxEventBytes the largest encoded event, which the relay's producer is configured to take
     */
    public function __construct(
        private Connection $connection,
        private CommandScope $commands,
        private TenantContext $tenants,
        private EventTrace $trace,
        private EventTopics $topics,
        private int $maxEventBytes = self::DEFAULT_MAX_EVENT_BYTES,
        private ?RepresentedUser $representedUser = null,
        private ?string $contracts = null,
    ) {
        if ($maxEventBytes < 1) {
            throw new InvalidArgumentException('The largest event must be at least one byte.');
        }
    }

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
        if (preg_match('/^([a-z][a-z0-9-]*)[.]([a-z][a-z0-9-]*)[.][a-z][a-z0-9-]*[.]v[1-9][0-9]*$/D', $type, $parts) !== 1) {
            throw new InvalidArgumentException('Invalid versioned event type.');
        }
        if ($aggregateVersion < 1 || $aggregateVersion > 2147483647) {
            throw new InvalidArgumentException('Expected a positive CloudEvents integer for the aggregate version.');
        }
        $topic = $this->topics->of($type);

        $traceparent = $this->trace->traceparent();
        $id = new Ulid();
        $now = new DateTimeImmutable();
        $event = (object) [
            'specversion' => '1.0',
            'type' => $type,
            'source' => 'urn:gm:' . $parts[1],
            'subject' => $aggregateId->toRfc4122(),
            'id' => $id->toBase32(),
            'time' => $now->format(DATE_RFC3339),
            'datacontenttype' => 'application/json',
        ];
        if (null !== $tenant) {
            $event->tenant = $tenant->toBase32();
        }
        $event->actor = (string) $actor;
        $event->aggregateversion = $aggregateVersion;
        $event->traceparent = $traceparent;
        $event->data = (object) $data;
        if ($actor->type === PrincipalType::Service) {
            $user = $this->representedUser?->forService($actor);
            if ($user !== null) {
                $event->onbehalfof = (string) Principal::user($user);
            }
        }
        $payload = json_encode($event, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        if (strlen($payload) > $this->maxEventBytes) {
            throw new EventTooLarge($type, strlen($payload), $this->maxEventBytes);
        }
        if ($this->contracts !== null) {
            // The contract checks the stored JSON, in which nested data fields are objects.
            $stored = json_decode($payload, flags: JSON_THROW_ON_ERROR);
            if (!$stored instanceof stdClass) {
                throw new LogicException('Expected the event to encode as a JSON object.');
            }
            new EventContract($this->contracts, $type)->assertProduced($stored);
        }

        $this->connection->insert('outbox', [
            'tenant_id' => $tenant?->toRfc4122(),
            'id' => $id->toRfc4122(),
            'aggregatetype' => $parts[2],
            'aggregateid' => $event->subject,
            'aggregate_version' => $aggregateVersion,
            'type' => $type,
            'topic' => $topic,
            'payload' => $payload,
            'traceparent' => $traceparent,
            'created_at' => $now,
        ], ['created_at' => Types::DATETIMETZ_IMMUTABLE]);

        return $id;
    }
}
