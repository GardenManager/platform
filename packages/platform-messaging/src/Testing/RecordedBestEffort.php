<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Testing;

use GardenManager\PHPStan\WorkerState;
use GardenManager\Platform\Messaging\BestEffort\BestEffortPublisher;
use GardenManager\Platform\Messaging\Outbox\EncodedEvent;
use stdClass;

/**
 * The best-effort publisher of the test environment, without a broker: it keeps the events, across the kernels of a
 * test, until clear().
 */
#[WorkerState(reason: 'A test reads the events of every kernel it booted, and clears them.')]
final class RecordedBestEffort implements BestEffortPublisher
{
    /** @var list<EncodedEvent> */
    private static array $events = [];

    public function publish(EncodedEvent $event): bool
    {
        self::$events[] = $event;

        return true;
    }

    /**
     * @phpstan-impure
     *
     * @return list<stdClass> the events as Kafka would get them
     */
    public static function events(): array
    {
        return array_map(static function (EncodedEvent $event): stdClass {
            /** @var stdClass */
            return json_decode($event->payload, flags: JSON_THROW_ON_ERROR);
        }, self::$events);
    }

    public static function clear(): void
    {
        self::$events = [];
    }
}
