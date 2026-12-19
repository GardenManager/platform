<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Tests\Integration\Kafka;

use DateTimeImmutable;
use GardenManager\Platform\Messaging\Consumer\KafkaEventSource;
use GardenManager\Platform\Messaging\Kafka\KafkaLog;
use GardenManager\Platform\Messaging\Outbox\OutboxEmitter;
use GardenManager\Platform\Messaging\Relay\KafkaPublisher;
use GardenManager\Platform\Messaging\Relay\PendingEvent;
use GardenManager\Platform\Messaging\Tests\Fixture\Consumer\ConsumerKernel;
use GardenManager\Platform\Messaging\Tests\Fixture\Relay\RecordingLogger;
use GardenManager\Platform\Observability\Testing\CapturedLog;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LogLevel;
use Psr\Log\NullLogger;
use Symfony\Component\Uid\Ulid;

/**
 * The log lines and errors of librdkafka clients that reach no broker.
 */
#[CoversClass(KafkaLog::class)]
final class KafkaLogTest extends TestCase
{
    private const string NOWHERE = '127.0.0.1:1';
    private const string TRACEPARENT = '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01';

    public function testTheLinesOfAProducerWaitInItsQueueUntilItIsPolled(): void
    {
        $logger = new RecordingLogger();
        $publisher = new KafkaPublisher(['bootstrap.servers' => self::NOWHERE], OutboxEmitter::DEFAULT_MAX_EVENT_BYTES, new KafkaLog($logger));
        try {
            $publisher->send(new PendingEvent(1, new Ulid()->toRfc4122(), 'audit.events.v1', new Ulid()->toRfc4122(), '{}', self::TRACEPARENT, new DateTimeImmutable()));
            usleep(1_000_000);

            self::assertSame([], self::records($logger));

            $deadline = microtime(true) + 10;
            while ((null === self::find($logger, 'FAIL') || null === self::allBrokersDown($logger)) && microtime(true) < $deadline) {
                $publisher->wait(100);
            }
        } finally {
            $publisher->restart();
        }

        self::assertSame(['level' => LogLevel::INFO, 'context' => ['facility' => 'CONFWARN', 'client' => KafkaPublisher::CLIENT, 'thread' => 'app']], self::levelAndContext(self::find($logger, 'CONFWARN')));
        $fail = self::find($logger, 'FAIL');
        self::assertNotNull($fail);
        self::assertSame(LogLevel::ERROR, $fail['level']);
        self::assertSame(KafkaPublisher::CLIENT, $fail['context']['client'] ?? null);
        self::assertStringContainsString(self::NOWHERE, $fail['message']);
        self::assertSame(LogLevel::WARNING, self::allBrokersDown($logger)['level'] ?? null);
        $transport = [];
        foreach (self::records($logger) as $record) {
            if (RD_KAFKA_RESP_ERR__TRANSPORT === ($record['context']['code'] ?? null)) {
                $transport[] = $record['level'];
            }
        }
        self::assertContains(LogLevel::DEBUG, $transport);
        self::assertSame([], array_values(array_filter($transport, static fn(mixed $level): bool => LogLevel::DEBUG !== $level)));
    }

    public function testTheConsumerServesItsLinesWhileItWaitsForRecords(): void
    {
        $logger = new RecordingLogger();
        $source = new KafkaEventSource(['bootstrap.servers' => self::NOWHERE, 'group.id' => 'kafka-log-' . new Ulid()], ['sample.events.v1'], new NullLogger(), new KafkaLog($logger));
        $source->open();
        try {
            $deadline = microtime(true) + 10;
            while (null === self::find($logger, 'FAIL') && microtime(true) < $deadline) {
                $source->receive(100);
            }
        } finally {
            $source->close();
        }

        $fail = self::find($logger, 'FAIL');
        self::assertSame(LogLevel::ERROR, $fail['level'] ?? null);
        self::assertSame(KafkaEventSource::CLIENT, $fail['context']['client'] ?? null);
    }

    public function testAServiceWritesTheLinesAsJsonLinesOfTheKafkaChannel(): void
    {
        $_SERVER['KAFKA_BROKERS'] = 'kafka:9092';
        $kernel = new ConsumerKernel('test');
        try {
            $kernel->boot();
            $container = $kernel->getContainer()->get('test.service_container');
            self::assertInstanceOf(ContainerInterface::class, $container);
            $log = $container->get(KafkaLog::class);
            self::assertInstanceOf(KafkaLog::class, $log);
            CapturedLog::clear();

            $log->line(KafkaEventSource::CLIENT, 3, 'FAIL', '[thrd:kafka:9092/bootstrap]: kafka:9092/1: Connect to ipv4#172.25.0.3:9092 failed: Connection refused (after 1ms in state CONNECT)');

            self::assertSame([[
                'level' => 'error',
                'channel' => KafkaLog::CHANNEL,
                'message' => 'kafka:9092/1: Connect to ipv4#172.25.0.3:9092 failed: Connection refused (after 1ms in state CONNECT)',
                'trace_id' => null,
                'span_id' => null,
                'tenant_id' => null,
                'principal_id' => null,
                'context' => ['facility' => 'FAIL', 'client' => KafkaEventSource::CLIENT, 'thread' => 'kafka:9092/bootstrap'],
                'extra' => [],
            ]], array_map(static fn(array $record): array => array_diff_key($record, ['datetime' => true]), CapturedLog::records()));
        } finally {
            $kernel->shutdown();
            unset($_SERVER['KAFKA_BROKERS']);
        }
    }

    /**
     * @return list<array{level: mixed, message: string, context: array<mixed>}>
     */
    private static function records(RecordingLogger $logger): array
    {
        return $logger->records;
    }

    /**
     * @return array{level: mixed, message: string, context: array<mixed>}|null the first log line of the facility
     */
    private static function find(RecordingLogger $logger, string $facility): ?array
    {
        return array_find($logger->records, static fn(array $record): bool => $facility === ($record['context']['facility'] ?? null));
    }

    /**
     * @return array{level: mixed, message: string, context: array<mixed>}|null
     */
    private static function allBrokersDown(RecordingLogger $logger): ?array
    {
        return array_find($logger->records, static fn(array $record): bool => RD_KAFKA_RESP_ERR__ALL_BROKERS_DOWN === ($record['context']['code'] ?? null));
    }

    /**
     * @param array{level: mixed, message: string, context: array<mixed>}|null $record
     *
     * @return array{level: mixed, context: array<mixed>}|null
     */
    private static function levelAndContext(?array $record): ?array
    {
        return null === $record ? null : ['level' => $record['level'], 'context' => $record['context']];
    }
}
