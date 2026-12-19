<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Tests\Unit\Relay;

use DateTimeImmutable;
use GardenManager\Platform\Messaging\Kafka\KafkaLog;
use GardenManager\Platform\Messaging\Outbox\OutboxEmitter;
use GardenManager\Platform\Messaging\Relay\KafkaPublisher;
use GardenManager\Platform\Messaging\Relay\PendingEvent;
use GardenManager\Platform\Messaging\Relay\PublishFailed;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RdKafka\Exception as KafkaException;
use Symfony\Component\Uid\Ulid;

/**
 * The producer of the relay against the size of the records it queues, which librdkafka checks before it reaches a
 * broker: the largest event the emitter stores, with its key and headers, is a record it takes.
 */
#[CoversClass(KafkaPublisher::class)]
final class KafkaPublisherTest extends TestCase
{
    private const string TRACEPARENT = '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01';

    #[TestWith([1024])]
    #[TestWith([OutboxEmitter::DEFAULT_MAX_EVENT_BYTES])]
    #[TestWith([983040])]
    public function testTheProducerTakesAnEventOfTheLargestSize(int $largest): void
    {
        $publisher = self::publisher($largest);
        try {
            $publisher->send(self::event(1, $largest));

            self::assertSame(1, $publisher->outstanding());
        } finally {
            $publisher->abandon();
        }
    }

    public function testTheProducerRefusesARecordBeyondTheRoomOfTheLargestEvent(): void
    {
        $publisher = self::publisher(OutboxEmitter::DEFAULT_MAX_EVENT_BYTES);
        try {
            $publisher->send(self::event(1, OutboxEmitter::DEFAULT_MAX_EVENT_BYTES + KafkaPublisher::RECORD_HEADROOM));
            self::fail('The producer took a record larger than its message.max.bytes.');
        } catch (PublishFailed $exception) {
            $previous = $exception->getPrevious();
            self::assertInstanceOf(KafkaException::class, $previous);
            self::assertSame(RD_KAFKA_RESP_ERR_MSG_SIZE_TOO_LARGE, $previous->getCode());
        } finally {
            $publisher->abandon();
        }
    }

    public function testAQueueOfTheLeastSizeItAcceptsTakesARecordOfTheLargestEvent(): void
    {
        $publisher = new KafkaPublisher(['bootstrap.servers' => '127.0.0.1:9', 'queue.buffering.max.kbytes' => '257'], OutboxEmitter::DEFAULT_MAX_EVENT_BYTES, new KafkaLog(new NullLogger()));
        try {
            $publisher->send(self::event(1, OutboxEmitter::DEFAULT_MAX_EVENT_BYTES));

            self::assertSame(1, $publisher->outstanding());
        } finally {
            $publisher->abandon();
        }
    }

    public function testAQueueTooSmallForARecordOfTheLargestEventIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('queue.buffering.max.kbytes must be at least 257');

        new KafkaPublisher(['bootstrap.servers' => '127.0.0.1:9', 'queue.buffering.max.kbytes' => '256'], OutboxEmitter::DEFAULT_MAX_EVENT_BYTES, new KafkaLog(new NullLogger()));
    }

    public function testMessageMaxBytesFollowsOnlyFromTheLargestEvent(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new KafkaPublisher(['bootstrap.servers' => '127.0.0.1:9', 'message.max.bytes' => '100000000'], OutboxEmitter::DEFAULT_MAX_EVENT_BYTES, new KafkaLog(new NullLogger()));
    }

    private static function publisher(int $largest): KafkaPublisher
    {
        // Nothing listens there; librdkafka refuses an oversized record before it connects.
        return new KafkaPublisher(['bootstrap.servers' => '127.0.0.1:9'], $largest, new KafkaLog(new NullLogger()));
    }

    private static function event(int $position, int $bytes): PendingEvent
    {
        return new PendingEvent($position, new Ulid()->toRfc4122(), 'audit.events.v1', new Ulid()->toRfc4122(), str_repeat('x', $bytes), self::TRACEPARENT, new DateTimeImmutable());
    }
}
