<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Tests\Fixture\Consumer;

use GardenManager\Platform\Messaging\Consumer\Record;
use GardenManager\Platform\Messaging\Tests\Fixture\OutboxTable;
use Symfony\Component\Uid\Ulid;

/**
 * Records of sample events, as the relay publishes them.
 */
final class Samples
{
    public const string TRACE_ID = '4bf92f3577b34da6a3ce929d0e0e4736';
    public const string PARENT_ID = '00f067aa0ba902b7';

    /**
     * @param array<string, mixed> $changes attributes of the event to replace, null to remove one
     */
    public static function record(int $offset, ?Ulid $aggregate = null, int $version = 1, array $changes = [], int $partition = 0): Record
    {
        $event = self::event($aggregate, $version, $changes);

        return new Record(
            OutboxTable::TOPIC,
            $partition,
            $offset,
            is_string($event['subject'] ?? null) ? $event['subject'] : null,
            json_encode($event, JSON_THROW_ON_ERROR),
            ['traceparent' => OutboxTable::TRACEPARENT, 'content-type' => 'application/cloudevents+json; charset=UTF-8'],
        );
    }

    /**
     * @param array<string, mixed> $changes
     *
     * @return array<string, mixed>
     */
    public static function event(?Ulid $aggregate = null, int $version = 1, array $changes = []): array
    {
        $aggregate ??= new Ulid();
        $event = [
            'specversion' => '1.0',
            'type' => OutboxTable::TYPE,
            'source' => 'urn:gm:audit',
            'subject' => $aggregate->toRfc4122(),
            'id' => new Ulid()->toBase32(),
            'time' => '2026-12-15T10:00:00Z',
            'datacontenttype' => 'application/json',
            'tenant' => new Ulid()->toBase32(),
            'actor' => 'service:consumer-check',
            'aggregateversion' => $version,
            'traceparent' => OutboxTable::TRACEPARENT,
            'data' => ['resourceId' => $aggregate->toBase32()],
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
     * A record whose value is not a sample event.
     */
    public static function raw(int $offset, ?string $value, int $partition = 0): Record
    {
        return new Record(OutboxTable::TOPIC, $partition, $offset, 'key', $value, ['content-type' => 'application/octet-stream']);
    }
}
