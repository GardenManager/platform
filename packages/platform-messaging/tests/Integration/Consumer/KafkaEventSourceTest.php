<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Tests\Integration\Consumer;

use GardenManager\Platform\Messaging\Consumer\KafkaEventSource;
use GardenManager\Platform\Messaging\Kafka\KafkaLog;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Uid\Ulid;

#[CoversClass(KafkaEventSource::class)]
final class KafkaEventSourceTest extends TestCase
{
    public function testCloseStopsTheThreadsOfLibrdkafka(): void
    {
        $before = self::threads();
        // No broker listens there; librdkafka starts its threads all the same.
        $source = new KafkaEventSource(['bootstrap.servers' => '127.0.0.1:1', 'group.id' => 'event-source-' . new Ulid()], ['sample.events.v1'], new NullLogger(), new KafkaLog(new NullLogger()));

        $source->open();
        self::assertGreaterThan($before, self::threads());

        $source->close();
        // A joined thread leaves /proc/self/task a moment after its join returned.
        $deadline = microtime(true) + 1;
        while (self::threads() > $before && microtime(true) < $deadline) {
            usleep(10_000);
        }
        self::assertSame($before, self::threads());
    }

    private static function threads(): int
    {
        $tasks = glob('/proc/self/task/*', GLOB_ONLYDIR);

        return false === $tasks ? 0 : count($tasks);
    }
}
