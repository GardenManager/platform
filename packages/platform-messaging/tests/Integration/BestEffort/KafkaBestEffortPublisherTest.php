<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Tests\Integration\BestEffort;

use DateTimeImmutable;
use GardenManager\Platform\Messaging\BestEffort\KafkaBestEffortPublisher;
use GardenManager\Platform\Messaging\Kafka\KafkaLog;
use GardenManager\Platform\Messaging\Outbox\EncodedEvent;
use GardenManager\Platform\Messaging\Outbox\OutboxEmitter;
use GardenManager\Platform\Messaging\Relay\KafkaPublisher;
use GardenManager\Platform\Messaging\Relay\PublishFailed;
use GardenManager\Platform\Messaging\Tests\Fixture\Relay\RecordingLogger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RdKafka\Producer;
use ReflectionProperty;
use Symfony\Component\Uid\Ulid;

/**
 * The best-effort publisher without a broker; make test-identity-events sends through one and stops it.
 */
#[CoversClass(KafkaBestEffortPublisher::class)]
#[CoversClass(EncodedEvent::class)]
final class KafkaBestEffortPublisherTest extends TestCase
{
    private const string NOWHERE = '127.0.0.1:1';
    private const int BOUND = 100;

    /** What a loaded machine may add to the bound. */
    private const int SLACK = 400;

    public function testAnEventThatNoBrokerConfirmsIsGivenUpWithinTheBoundAndLeavesTheQueueEmpty(): void
    {
        $publisher = new KafkaBestEffortPublisher(['bootstrap.servers' => self::NOWHERE], OutboxEmitter::DEFAULT_MAX_EVENT_BYTES, self::BOUND, new KafkaLog(new NullLogger()));

        for ($request = 0; $request < 5; ++$request) {
            $started = hrtime(true);
            self::assertFalse($publisher->publish(self::event('{}')));
            self::assertLessThan(self::BOUND + self::SLACK, (hrtime(true) - $started) / 1_000_000);

            self::assertSame(0, self::producerOf($publisher)?->getOutQLen() ?? 0, 'No event waits for the next request.');
        }
    }

    public function testAnEventTheProducerRefusesFailsAtOnce(): void
    {
        $publisher = new KafkaBestEffortPublisher(['bootstrap.servers' => self::NOWHERE], 1024, 10_000, new KafkaLog(new NullLogger()));

        $started = hrtime(true);
        self::assertRefused($publisher, self::event(str_repeat('x', 1024 + KafkaPublisher::RECORD_HEADROOM)), 'Message size too large');
        self::assertLessThan(5_000, (hrtime(true) - $started) / 1_000_000);
    }

    public function testASettingThatLibrdkafkaDoesNotKnowFailsEveryEventWithItsName(): void
    {
        $publisher = new KafkaBestEffortPublisher(['bootstrap.servers' => self::NOWHERE, 'securty.protocol' => 'ssl'], 1024, self::BOUND, new KafkaLog(new NullLogger()));

        self::assertRefused($publisher, self::event('{}'), 'securty.protocol');
        self::assertRefused($publisher, self::event('{}'), 'securty.protocol');
    }

    /**
     * As after a fatal error of librdkafka, from which a producer never recovers.
     */
    public function testAfterARefusalTheNextEventGetsAnotherProducer(): void
    {
        $publisher = new KafkaBestEffortPublisher(['bootstrap.servers' => self::NOWHERE], 1024, self::BOUND, new KafkaLog(new NullLogger()));
        $publisher->publish(self::event('{}'));
        $refusing = self::producerOf($publisher);
        self::assertNotNull($refusing);

        self::assertRefused($publisher, self::event(str_repeat('x', 1024 + KafkaPublisher::RECORD_HEADROOM)), 'Message size too large');

        self::assertFalse($publisher->publish(self::event('{}')), 'The next event waits for a broker again.');
        self::assertNotNull(self::producerOf($publisher));
        self::assertNotSame($refusing, self::producerOf($publisher));
    }

    private static function assertRefused(KafkaBestEffortPublisher $publisher, EncodedEvent $event, string $reason): void
    {
        try {
            $publisher->publish($event);
            self::fail('The producer took the event.');
        } catch (PublishFailed $failure) {
            self::assertStringContainsString($reason, $failure->getMessage());
        }
    }

    private static function producerOf(KafkaBestEffortPublisher $publisher): ?Producer
    {
        $producer = new ReflectionProperty(KafkaBestEffortPublisher::class, 'producer')->getValue($publisher);
        self::assertTrue(null === $producer || $producer instanceof Producer);

        return $producer;
    }

    public function testTheLinesOfItsProducerNameTheClient(): void
    {
        $logger = new RecordingLogger();
        $publisher = new KafkaBestEffortPublisher(['bootstrap.servers' => self::NOWHERE], OutboxEmitter::DEFAULT_MAX_EVENT_BYTES, self::BOUND, new KafkaLog($logger));

        $clients = [];
        for ($deadline = microtime(true) + 10; [] === $clients && microtime(true) < $deadline;) {
            $publisher->publish(self::event('{}'));
            $clients = array_column(array_column($logger->records, 'context'), 'client');
        }

        self::assertNotSame([], $clients);
        foreach ($clients as $client) {
            self::assertSame(KafkaBestEffortPublisher::CLIENT, $client);
        }
    }

    private static function event(string $payload): EncodedEvent
    {
        return new EncodedEvent(new Ulid(), new Ulid(), 'audit.resource.read.v1', 'audit.events.v1', 'resource', new Ulid(), 1, '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01', new DateTimeImmutable(), $payload);
    }
}
