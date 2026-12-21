<?php

declare(strict_types=1);

namespace GardenManager\Audit\Tests\Fixture\AuditLog;

use GardenManager\Audit\AuditLog\Infrastructure\Messaging\DataChangedHandler;
use GardenManager\Platform\Messaging\Consumer\Record;
use GardenManager\Platform\Messaging\Testing\EventContract;
use RuntimeException;
use stdClass;
use Symfony\Component\Uid\Ulid;

/**
 * Audit events, of data changes unless a type is named, as the relay publishes them on the audit topic.
 */
final class AuditEvents
{
    public const string TOPIC = 'audit.events.v1';
    public const string ACTOR = 'user:41f00e5b-bb1e-517f-a24b-23cabd50aa4a';
    public const string SERVICE = 'service:identity';

    /**
     * A valid change of a tenant's status, of a new event and tenant, now and in a trace of its own. An empty object of
     * the data is a stdClass, which JSON keeps an object.
     *
     * @param array<string, mixed> $changes attributes of the event to replace, null to remove one
     *
     * @return array<string, mixed>
     */
    public static function event(array $changes = []): array
    {
        $tenant = new Ulid();
        $event = [
            'specversion' => '1.0',
            'id' => new Ulid()->toBase32(),
            'source' => 'urn:gm:audit',
            'type' => DataChangedHandler::TYPE,
            'subject' => new Ulid()->toRfc4122(),
            'time' => gmdate('Y-m-d\TH:i:s\Z'),
            'datacontenttype' => 'application/json',
            'tenant' => $tenant->toBase32(),
            'actor' => self::ACTOR,
            'aggregateversion' => 1,
            'traceparent' => sprintf('00-%s-%s-01', bin2hex(random_bytes(16)), bin2hex(random_bytes(8))),
            'data' => [
                'action' => 'update',
                'resourceType' => 'identity.tenant',
                'resourceId' => $tenant->toRfc4122(),
                'before' => ['status' => 'active'],
                'after' => ['status' => 'suspended'],
            ],
        ];
        foreach ($changes as $name => $value) {
            if (null === $value) {
                unset($event[$name]);
            } else {
                $event[$name] = $value;
            }
        }

        return $event;
    }

    /**
     * The example of the type in the contracts, which its schema accepts.
     *
     * @return array<string, mixed>
     */
    public static function example(string $type = DataChangedHandler::TYPE): array
    {
        $example = json_decode(json_encode(self::contract($type)->example(), JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);

        return is_array($example) ? self::keyed($example) : throw new RuntimeException('Expected the example as an object.');
    }

    /**
     * Fails unless the schema of the type of the event accepts it.
     *
     * @param array<string, mixed> $event
     */
    public static function assertValid(array $event): void
    {
        $type = $event['type'] ?? null;
        $object = json_decode(json_encode($event, JSON_THROW_ON_ERROR), flags: JSON_THROW_ON_ERROR);
        self::contract(is_string($type) ? $type : throw new RuntimeException('The event has no type.'))
            ->assertProduced($object instanceof stdClass ? $object : throw new RuntimeException('Expected the event as an object.'));
    }

    /**
     * @param array<string, mixed> $event
     */
    public static function record(array $event, int $offset = 0): Record
    {
        $traceparent = $event['traceparent'] ?? null;

        return new Record(
            self::TOPIC,
            0,
            $offset,
            is_string($event['subject'] ?? null) ? $event['subject'] : null,
            json_encode($event, JSON_THROW_ON_ERROR),
            is_string($traceparent) ? ['traceparent' => $traceparent] : [],
        );
    }

    /**
     * The trace id of the traceparent of the event.
     *
     * @param array<string, mixed> $event
     */
    public static function traceId(array $event): string
    {
        $traceparent = $event['traceparent'] ?? null;

        return is_string($traceparent) ? substr($traceparent, 3, 32) : throw new RuntimeException('The event has no traceparent.');
    }

    public static function contracts(): string
    {
        return dirname(__DIR__, 5) . '/contracts/events';
    }

    private static function contract(string $type): EventContract
    {
        return new EventContract(self::contracts(), $type);
    }

    /**
     * @param array<mixed> $values
     *
     * @return array<string, mixed>
     */
    private static function keyed(array $values): array
    {
        $keyed = [];
        foreach ($values as $key => $value) {
            $keyed[(string) $key] = $value;
        }

        return $keyed;
    }
}
