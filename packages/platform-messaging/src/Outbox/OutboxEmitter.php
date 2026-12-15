<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Outbox;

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

final readonly class OutboxEmitter
{
    public function __construct(
        private Connection $connection,
        private CommandScope $commands,
        private TenantContext $tenants,
        private EventTrace $trace,
        private EventTopics $topics,
        private ?RepresentedUser $representedUser = null,
        private ?string $contracts = null,
    ) {}

    /** @param array<string, mixed> $data nested objects as associative arrays or stdClass, an empty one as stdClass only */
    public function emit(string $type, Ulid $aggregateId, int $aggregateVersion, array $data): Ulid
    {
        $actor = $this->commands->actor();
        $tenant = $this->tenants->tenantId();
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
            'tenant' => $tenant->toBase32(),
            'actor' => (string) $actor,
            'aggregateversion' => $aggregateVersion,
            'traceparent' => $traceparent,
            'data' => (object) $data,
        ];
        if ($actor->type === PrincipalType::Service) {
            $user = $this->representedUser?->forService($actor);
            if ($user !== null) {
                $event->onbehalfof = (string) Principal::user($user);
            }
        }
        $payload = json_encode($event, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        if ($this->contracts !== null) {
            // The contract checks the stored JSON, in which nested data fields are objects.
            $stored = json_decode($payload, flags: JSON_THROW_ON_ERROR);
            if (!$stored instanceof stdClass) {
                throw new LogicException('Expected the event to encode as a JSON object.');
            }
            new EventContract($this->contracts, $type)->assertProduced($stored);
        }

        $this->connection->insert('outbox', [
            'tenant_id' => $tenant->toRfc4122(),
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
