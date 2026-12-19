<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Tests\Unit\Kafka;

use GardenManager\Platform\Messaging\Kafka\KafkaLog;
use GardenManager\Platform\Messaging\Tests\Fixture\Relay\RecordingLogger;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LogLevel;
use Stringable;

#[CoversClass(KafkaLog::class)]
final class KafkaLogTest extends TestCase
{
    private RecordingLogger $logger;
    private KafkaLog $log;

    protected function setUp(): void
    {
        $this->logger = new RecordingLogger();
        $this->log = new KafkaLog($this->logger);
    }

    #[TestWith([0, LogLevel::EMERGENCY])]
    #[TestWith([1, LogLevel::ALERT])]
    #[TestWith([2, LogLevel::CRITICAL])]
    #[TestWith([3, LogLevel::ERROR])]
    #[TestWith([4, LogLevel::WARNING])]
    #[TestWith([5, LogLevel::NOTICE])]
    #[TestWith([6, LogLevel::INFO])]
    #[TestWith([7, LogLevel::DEBUG])]
    #[TestWith([-1, LogLevel::EMERGENCY])]
    #[TestWith([8, LogLevel::DEBUG])]
    public function testEachSyslogLevelOfLibrdkafkaIsItsMonologLevel(int $level, string $expected): void
    {
        $this->log->line('relay', $level, 'FAIL', 'kafka:9092/1: Connect to ipv4#172.25.0.3:9092 failed: Connection refused (after 1ms in state CONNECT)');

        self::assertSame($expected, $this->logger->records[0]['level'] ?? null);
    }

    public function testTheTextIsTheMessageAndTheFacilityTheClientAndTheThreadAreTheContext(): void
    {
        $this->log->line('consumer', 3, 'FAIL', '[thrd:kafka:9092/bootstrap]: kafka:9092/1: Failed to resolve \'kafka:9092\': Temporary failure in name resolution (after 5ms in state CONNECT)');

        self::assertSame([[
            'level' => LogLevel::ERROR,
            'message' => 'kafka:9092/1: Failed to resolve \'kafka:9092\': Temporary failure in name resolution (after 5ms in state CONNECT)',
            'context' => ['facility' => 'FAIL', 'client' => 'consumer', 'thread' => 'kafka:9092/bootstrap'],
        ]], $this->logger->records);
    }

    public function testALineWithoutTheNameOfItsThreadKeepsItsText(): void
    {
        $this->log->line('consumer', 4, 'SESSTMOUT', 'Consumer group session timed out');

        self::assertSame([['level' => LogLevel::WARNING, 'message' => 'Consumer group session timed out', 'context' => ['facility' => 'SESSTMOUT', 'client' => 'consumer']]], $this->logger->records);
    }

    #[TestWith(['CONFWARN', '[thrd:app]: Configuration property enable.gapless.guarantee is experimental: When set to `true`, any error that could result in a gap in the produced message series when a batch of messages fails, will raise a fatal error (ERR__GAPLESS_GUARANTEE) and stop the producer.'])]
    #[TestWith(['GETPID', '[thrd:main]: Failed to acquire idempotence PID from broker kafka:9092/1: Broker: Coordinator load in progress: retrying'])]
    public function testTheExpectedWarningsAreInfo(string $facility, string $message): void
    {
        $this->log->line('relay', 4, $facility, $message);

        self::assertSame(LogLevel::INFO, $this->logger->records[0]['level'] ?? null);
    }

    #[TestWith(['CONFWARN', '[thrd:app]: Configuration property queue.buffering.max.ms is a deprecated alias'])]
    #[TestWith(['GETPID', '[thrd:main]: Failed to acquire idempotence PID from broker kafka:9092/1: Local: Broker transport failure: retrying'])]
    #[TestWith(['FAIL', '[thrd:main]: kafka:9092/1: enable.gapless.guarantee is experimental'])]
    public function testOtherWarningsStayWarnings(string $facility, string $message): void
    {
        $this->log->line('relay', 4, $facility, $message);

        self::assertSame(LogLevel::WARNING, $this->logger->records[0]['level'] ?? null);
    }

    public function testAllBrokersDownIsAWarningBecauseNoLogLineSaysIt(): void
    {
        $this->log->error('relay', RD_KAFKA_RESP_ERR__ALL_BROKERS_DOWN, '1/1 brokers are down');

        self::assertSame([[
            'level' => LogLevel::WARNING,
            'message' => 'The Kafka client {client} reported {error}: {reason}',
            'context' => ['client' => 'relay', 'error' => 'Local: All broker connections are down', 'reason' => '1/1 brokers are down', 'code' => RD_KAFKA_RESP_ERR__ALL_BROKERS_DOWN],
        ]], $this->logger->records);
    }

    #[TestWith([RD_KAFKA_RESP_ERR__TRANSPORT])]
    #[TestWith([RD_KAFKA_RESP_ERR__RESOLVE])]
    #[TestWith([RD_KAFKA_RESP_ERR__FATAL])]
    public function testAnErrorThatALogLineSaysAsWellIsDebug(int $error): void
    {
        $this->log->error('dead-letters', $error, 'kafka:9092/1: Connect to ipv4#172.25.0.3:9092 failed: Connection refused (after 1ms in state CONNECT)');

        self::assertSame(LogLevel::DEBUG, $this->logger->records[0]['level'] ?? null);
    }

    public function testALineBelongsToNoTraceWhileTheSpanOfARecordIsActive(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<bool> whether a span was current at each record */
            public array $traced = [];

            public function log(mixed $level, string|Stringable $message, array $context = []): void
            {
                $this->traced[] = Span::getCurrent()->getContext()->isValid();
            }
        };
        $log = new KafkaLog($logger);
        $scope = Span::wrap(SpanContext::create('4bf92f3577b34da6a3ce929d0e0e4736', '00f067aa0ba902b7'))->activate();
        try {
            $log->line('consumer', 3, 'FAIL', 'kafka:9092/1: Connect to ipv4#172.25.0.3:9092 failed: Connection refused (after 1ms in state CONNECT)');
            $log->error('consumer', RD_KAFKA_RESP_ERR__ALL_BROKERS_DOWN, '1/1 brokers are down');

            self::assertTrue(Span::getCurrent()->getContext()->isValid());
        } finally {
            $scope->detach();
        }

        self::assertSame([false, false], $logger->traced);
    }
}
