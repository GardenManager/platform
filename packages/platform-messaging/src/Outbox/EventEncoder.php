<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Outbox;

use DateTimeImmutable;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Authorization\PrincipalType;
use GardenManager\Platform\Messaging\Testing\EventContract;
use InvalidArgumentException;
use LogicException;
use stdClass;
use Symfony\Component\Uid\Ulid;

/**
 * Encodes an event as the structured CloudEvent of its type, with its topic and the trace of the request or message.
 * An event longer than the limit is refused with EventTooLarge; the test environment checks each one against its schema.
 */
final readonly class EventEncoder
{
    /**
     * @param int $maxEventBytes the largest encoded event, which the producers are configured to take
     */
    public function __construct(
        private EventTrace $trace,
        private EventTopics $topics,
        private int $maxEventBytes = OutboxEmitter::DEFAULT_MAX_EVENT_BYTES,
        private ?RepresentedUser $representedUser = null,
        private ?string $contracts = null,
    ) {
        if ($maxEventBytes < 1) {
            throw new InvalidArgumentException('The largest event must be at least one byte.');
        }
    }

    /**
     * @param Ulid|null            $tenant the tenant of the event, null for a fact of the cell
     * @param array<string, mixed> $data   nested objects as associative arrays or stdClass, an empty one as stdClass only
     */
    public function encode(Principal $actor, ?Ulid $tenant, string $type, Ulid $aggregateId, int $aggregateVersion, array $data): EncodedEvent
    {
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

        return new EncodedEvent($id, $tenant, $type, $topic, $parts[2], $aggregateId, $aggregateVersion, $traceparent, $now, $payload);
    }
}
