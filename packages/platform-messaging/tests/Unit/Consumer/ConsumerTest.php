<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Tests\Unit\Consumer;

use DateTimeImmutable;
use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Exception\ConnectionException;
use Doctrine\DBAL\Exception\DeadlockException;
use GardenManager\Platform\Messaging\Consumer\ConsumedEvent;
use GardenManager\Platform\Messaging\Consumer\Consumer;
use GardenManager\Platform\Messaging\Consumer\ConsumerMetrics;
use GardenManager\Platform\Messaging\Consumer\ConsumerOptions;
use GardenManager\Platform\Messaging\Consumer\DeadLetterReason;
use GardenManager\Platform\Messaging\Consumer\EventDecoder;
use GardenManager\Platform\Messaging\Consumer\EventHandlers;
use GardenManager\Platform\Messaging\Consumer\ProcessOutcome;
use GardenManager\Platform\Messaging\Consumer\UnprocessableEvent;
use GardenManager\Platform\Messaging\Tests\Fixture\Consumer\InMemoryInboxRetention;
use GardenManager\Platform\Messaging\Tests\Fixture\Consumer\NoHandler;
use GardenManager\Platform\Messaging\Tests\Fixture\Consumer\RecordingDeadLetters;
use GardenManager\Platform\Messaging\Tests\Fixture\Consumer\SampleOutage;
use GardenManager\Platform\Messaging\Tests\Fixture\Consumer\Samples;
use GardenManager\Platform\Messaging\Tests\Fixture\Consumer\ScriptedProcessor;
use GardenManager\Platform\Messaging\Tests\Fixture\Consumer\ScriptedSource;
use GardenManager\Platform\Messaging\Tests\Fixture\OutboxTable;
use GardenManager\Platform\Messaging\Tests\Fixture\Relay\RecordingLogger;
use GardenManager\Platform\Observability\Testing\RecordedMetrics;
use GardenManager\Platform\Observability\Testing\RecordedSpans;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\SDK\Trace\EventInterface;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Uid\Ulid;
use Throwable;

#[CoversClass(Consumer::class)]
final class ConsumerTest extends TestCase
{
    private MockClock $clock;
    private ScriptedSource $source;
    private ScriptedProcessor $processor;
    private RecordingDeadLetters $deadLetters;
    private InMemoryInboxRetention $inbox;
    private RecordingLogger $logger;
    private RecordedMetrics $metrics;
    private RecordedSpans $spans;
    private Consumer $consumer;

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-12-15 10:00:00');
        $this->source = new ScriptedSource($this->clock);
        $this->processor = new ScriptedProcessor();
        $this->deadLetters = new RecordingDeadLetters();
        $this->inbox = new InMemoryInboxRetention();
        $this->logger = new RecordingLogger();
        $this->metrics = RecordedMetrics::start();
        $this->spans = RecordedSpans::start();
        $handlers = new EventHandlers(new ServiceLocator([OutboxTable::TYPE => static fn(): NoHandler => new NoHandler()]));
        $this->consumer = new Consumer(
            $this->source,
            new EventDecoder(dirname(__DIR__, 5) . '/contracts/events', $handlers),
            $handlers,
            $this->processor,
            $this->deadLetters,
            $this->inbox,
            new ConsumerMetrics(Globals::meterProvider(), 'audit.ingest'),
            $this->clock,
            $this->logger,
            new ConsumerOptions(group: 'audit.ingest', attempts: 5, backoff: 100, maxBackoff: 1000, pollTimeout: 50, metricsInterval: 1000, inboxRetention: 30, pruneInterval: 60_000, pruneBatch: 2),
        );
    }

    protected function tearDown(): void
    {
        $this->spans->stop();
        $this->metrics->stop();
    }

    public function testAnEventIsHandledInAConsumerSpanOfItsTraceAndThenCommitted(): void
    {
        $this->source->add(Samples::record(0));
        $this->stopWhenDrained();

        $this->consumer->run();

        self::assertTrue($this->source->opened);
        self::assertTrue($this->source->closed);
        self::assertSame(['audit.events.v1/0@0'], $this->source->commits);
        self::assertSame([Samples::TRACE_ID], array_column($this->processor->attempts, 'trace'));
        $spans = $this->spans->spans();
        self::assertCount(1, $spans);
        $span = $spans[0];
        self::assertSame('process audit.events.v1', $span->getName());
        self::assertSame(SpanKind::KIND_CONSUMER, $span->getKind());
        self::assertSame(Samples::TRACE_ID, $span->getTraceId());
        self::assertSame(Samples::PARENT_ID, $span->getParentSpanId());
        self::assertSame('audit.ingest', $span->getAttributes()->get('messaging.consumer.group.name'));
        self::assertSame(OutboxTable::TYPE, $span->getAttributes()->get('cloudevents.event_type'));
        self::assertSame(0, $span->getAttributes()->get('messaging.kafka.offset'));
        self::assertSame([], $span->getEvents());
        self::assertNull($span->getAttributes()->get(Consumer::FAILED_ATTEMPTS));
        self::assertSame([['value' => 1, 'attributes' => ['messaging.consumer.group.name' => 'audit.ingest', 'messaging.destination.name' => OutboxTable::TOPIC, 'outcome' => ConsumerMetrics::HANDLED]]], $this->metrics->points(ConsumerMetrics::PROCESSED));
    }

    public function testADuplicateIsCommittedWithoutItsHandler(): void
    {
        $this->source->add(Samples::record(0));
        $this->processor->outcomes[] = static fn(): ProcessOutcome => ProcessOutcome::HeldByInbox;
        $this->stopWhenDrained();

        $this->consumer->run();

        self::assertSame(['audit.events.v1/0@0'], $this->source->commits);
        self::assertSame(ConsumerMetrics::DUPLICATE, $this->metrics->points(ConsumerMetrics::PROCESSED)[0]['attributes']['outcome'] ?? null);
        self::assertContains('The inbox already holds the event {event_id}; its handler did not run again.', $this->logger->messages('info'));
    }

    public function testAnEventItsHandlerFindsProcessedBeforeIsCommittedAsADuplicateAtOnce(): void
    {
        $this->source->add(Samples::record(0));
        $this->processor->outcomes[] = static fn(): ProcessOutcome => ProcessOutcome::AlreadyProcessed;
        $this->stopWhenDrained();

        $this->consumer->run();

        self::assertCount(1, $this->processor->attempts);
        self::assertSame([], $this->deadLetters->sent);
        self::assertSame(['audit.events.v1/0@0'], $this->source->commits);
        self::assertSame([['value' => 1, 'attributes' => ['messaging.consumer.group.name' => 'audit.ingest', 'messaging.destination.name' => OutboxTable::TOPIC, 'outcome' => ConsumerMetrics::DUPLICATE]]], $this->metrics->points(ConsumerMetrics::PROCESSED));
        self::assertSame(0, $this->sum(ConsumerMetrics::RETRIED));
        self::assertContains('The handler of {type} found the event {event_id} processed before; the inbox holds it again.', $this->logger->messages('info'));
        self::assertNotContains('The inbox already holds the event {event_id}; its handler did not run again.', $this->logger->messages('info'));
    }

    public function testAnEventOfATypeWithoutAHandlerIsSkippedAndCommitted(): void
    {
        $this->source->add(Samples::record(0, changes: ['type' => 'audit.sample.archived.v1', 'tenant' => null]));
        $this->stopWhenDrained();

        $this->consumer->run();

        self::assertSame([], $this->processor->attempts);
        self::assertSame([], $this->deadLetters->sent);
        self::assertSame(['audit.events.v1/0@0'], $this->source->commits);
        self::assertSame(ConsumerMetrics::IGNORED, $this->metrics->points(ConsumerMetrics::PROCESSED)[0]['attributes']['outcome'] ?? null);
        self::assertSame([], $this->spans->spans());
    }

    public function testRecordsThatAreNoValidEventsAreDeadLetteredAndTheConsumerGoesOn(): void
    {
        $this->source->add(
            Samples::raw(0, 'not json'),
            Samples::raw(1, null),
            Samples::raw(2, '["a list"]'),
            Samples::raw(3, '{"id": "01KCD8VHCX3R41VM4NG9Y87DDP"}'),
            Samples::record(4, changes: ['tenant' => null]),
            Samples::record(5, changes: ['data' => ['resourceId' => 'not-a-ulid']]),
            Samples::record(6),
        );
        $this->stopWhenDrained();

        $this->consumer->run();

        self::assertSame([
            [0, DeadLetterReason::Undecodable, 'json'],
            [1, DeadLetterReason::Undecodable, 'json'],
            [2, DeadLetterReason::Undecodable, 'json'],
            [3, DeadLetterReason::Undecodable, 'type'],
            [4, DeadLetterReason::SchemaInvalid, 'schema'],
            [5, DeadLetterReason::SchemaInvalid, 'schema'],
        ], array_map(static fn(array $sent): array => [$sent['record']->offset, $sent['letter']->reason, $sent['letter']->error], $this->deadLetters->sent));
        foreach ($this->deadLetters->sent as $sent) {
            self::assertSame(0, $sent['letter']->attempts);
            self::assertSame('audit.ingest', $sent['letter']->group);
        }
        self::assertSame([6], $this->processor->offsets());
        self::assertCount(7, $this->source->commits);
        $schemaInvalid = $this->deadLetters->sent[4]['letter'] ?? self::fail();
        self::assertStringContainsString('tenant', $schemaInvalid->message);
        self::assertSame(6, $this->sum(ConsumerMetrics::DEAD_LETTERED));
        $spans = $this->spans->spans();
        self::assertCount(7, $spans);
        self::assertSame(StatusCode::STATUS_ERROR, $spans[0]->getStatus()->getCode());
        self::assertNotSame(Samples::TRACE_ID, $spans[0]->getTraceId());
        self::assertSame(Samples::TRACE_ID, $spans[4]->getTraceId());
    }

    public function testAFailedAttemptIsRetriedInPlaceWithThePartitionsPausedAndTheNextRecordWaits(): void
    {
        $aggregate = new Ulid();
        $this->source->add(Samples::record(0, $aggregate, 1), Samples::record(1, $aggregate, 2));
        $this->processor->outcomes = [self::failing(...), self::failing(...)];
        $this->stopWhenDrained();
        $started = $this->milliseconds();

        $this->consumer->run();

        self::assertSame([0, 0, 0, 1], $this->processor->offsets());
        self::assertSame(['audit.events.v1/0@0', 'audit.events.v1/0@1'], $this->source->commits);
        self::assertSame(2, $this->source->pauses);
        self::assertSame(2, $this->source->resumes);
        self::assertGreaterThanOrEqual(300, $this->milliseconds() - $started);
        self::assertSame(2, $this->sum(ConsumerMetrics::RETRIED));
        self::assertSame([], $this->deadLetters->sent);
        self::assertCount(2, $this->logger->messages('warning'));
    }

    public function testARecordThatArrivesDuringARetryIsConsumedAfterIt(): void
    {
        $this->source->unpaused[1] = true;
        $this->source->add(Samples::record(0), Samples::record(0, partition: 1));
        $this->processor->outcomes = [self::failing(...)];
        $this->stopWhenDrained();

        $this->consumer->run();

        self::assertSame(['audit.events.v1/0@0', 'audit.events.v1/1@0'], $this->source->commits);
        self::assertSame([0, 0, 1], array_column($this->processor->attempts, 'partition'));
        self::assertSame(['audit.events.v1/0@0', 'audit.events.v1/1@0'], $this->source->delivered);
    }

    public function testAHandlerThatKeepsFailingIsDeadLetteredAfterItsLastAttempt(): void
    {
        $this->source->add(Samples::record(0), Samples::record(1));
        $this->processor->outcomes = array_fill(0, 5, self::failing(...));
        $this->stopWhenDrained();
        $started = $this->milliseconds();

        $this->consumer->run();

        self::assertSame([0, 0, 0, 0, 0, 1], $this->processor->offsets());
        self::assertCount(1, $this->deadLetters->sent);
        $letter = $this->deadLetters->sent[0]['letter'] ?? self::fail();
        self::assertSame(DeadLetterReason::RetriesExhausted, $letter->reason);
        self::assertSame(RuntimeException::class, $letter->error);
        self::assertSame('Attempt 5 of audit.sample.recorded.v1 fails.', $letter->message);
        self::assertSame(5, $letter->attempts);
        // 100, 200, 400, 800 ms between the five attempts.
        self::assertGreaterThanOrEqual(1500, $this->milliseconds() - $started);
        self::assertLessThan(1500 + 4 * 50, $this->milliseconds() - $started);
        self::assertSame(['audit.events.v1/0@0', 'audit.events.v1/0@1'], $this->source->commits);
        self::assertSame(4, $this->sum(ConsumerMetrics::RETRIED));
        self::assertSame([['value' => 1, 'attributes' => ['messaging.consumer.group.name' => 'audit.ingest', 'messaging.destination.name' => OutboxTable::TOPIC, 'reason' => 'retries-exhausted']]], $this->metrics->points(ConsumerMetrics::DEAD_LETTERED));
        $span = $this->spans->spans()[0] ?? self::fail('No span was recorded.');
        self::assertSame([1, 2, 3, 4, 5], self::attempts($span));
        $last = $span->getEvents()[4] ?? self::fail('The span holds fewer than five events.');
        self::assertSame('Attempt 5 of audit.sample.recorded.v1 fails.', $last->getAttributes()->get('exception.message'));
        self::assertSame(5, $span->getAttributes()->get(Consumer::FAILED_ATTEMPTS));
    }

    public function testTheSpanOfARecordRetriedForLongHoldsTheFirstFailedAttemptsAndTheLast(): void
    {
        $this->source->add(Samples::record(0));
        $this->processor->outcomes = array_fill(0, 150, static fn(ConsumedEvent $event, int $attempt): never => throw new SampleOutage(sprintf('Attempt %d meets an outage.', $attempt)));
        $this->stopWhenDrained();

        $this->consumer->run();

        self::assertSame(['audit.events.v1/0@0'], $this->source->commits);
        $spans = $this->spans->spans();
        self::assertCount(1, $spans);
        $span = $spans[0];
        self::assertSame([...range(1, Consumer::RECORDED_FAILURES), 150], self::attempts($span));
        $last = $span->getEvents()[Consumer::RECORDED_FAILURES] ?? self::fail('The span holds no event of the last attempt.');
        self::assertSame('Attempt 150 meets an outage.', $last->getAttributes()->get('exception.message'));
        self::assertSame(SampleOutage::class, $last->getAttributes()->get('exception.type'));
        self::assertSame(150, $span->getAttributes()->get(Consumer::FAILED_ATTEMPTS));
        self::assertSame(0, $span->getTotalDroppedEvents());
    }

    public function testTheSpanOfARecordDeadLetteredAfterMoreThanTenFailedAttemptsHoldsTheLast(): void
    {
        $this->source->add(Samples::record(0));
        $this->processor->outcomes = [...array_fill(0, 10, self::outage(...)), ...array_fill(0, 5, self::failing(...))];
        $this->stopWhenDrained();

        $this->consumer->run();

        $letter = $this->deadLetters->sent[0]['letter'] ?? self::fail('No dead letter was sent.');
        self::assertSame([DeadLetterReason::RetriesExhausted, 15], [$letter->reason, $letter->attempts]);
        $span = $this->spans->spans()[0] ?? self::fail('No span was recorded.');
        self::assertSame([...range(1, Consumer::RECORDED_FAILURES), 15], self::attempts($span));
        $last = $span->getEvents()[Consumer::RECORDED_FAILURES] ?? self::fail('The span holds no event of the last attempt.');
        self::assertSame('Attempt 15 of audit.sample.recorded.v1 fails.', $last->getAttributes()->get('exception.message'));
        self::assertSame(15, $span->getAttributes()->get(Consumer::FAILED_ATTEMPTS));
        self::assertSame(StatusCode::STATUS_ERROR, $span->getStatus()->getCode());
    }

    public function testTheSpanOfAnEventRefusedAfterMoreThanTenFailedAttemptsHoldsTheRefusal(): void
    {
        $this->source->add(Samples::record(0));
        $this->processor->outcomes = [...array_fill(0, 12, self::outage(...)), static fn(): never => throw new UnprocessableEvent('Refused.')];
        $this->stopWhenDrained();

        $this->consumer->run();

        $letter = $this->deadLetters->sent[0]['letter'] ?? self::fail('No dead letter was sent.');
        self::assertSame([DeadLetterReason::Unprocessable, 13], [$letter->reason, $letter->attempts]);
        $span = $this->spans->spans()[0] ?? self::fail('No span was recorded.');
        self::assertSame([...range(1, Consumer::RECORDED_FAILURES), 13], self::attempts($span));
        $last = $span->getEvents()[Consumer::RECORDED_FAILURES] ?? self::fail('The span holds no event of the last attempt.');
        self::assertSame(UnprocessableEvent::class, $last->getAttributes()->get('exception.type'));
        self::assertSame(13, $span->getAttributes()->get(Consumer::FAILED_ATTEMPTS));
    }

    public function testTheSpanOfARecordGivenUpDuringItsRetriesHoldsItsLastFailedAttempt(): void
    {
        $this->source->add(Samples::record(0));
        $this->processor->outcomes = array_fill(0, 20, static fn(ConsumedEvent $event, int $attempt): never => throw new SampleOutage(sprintf('Attempt %d meets an outage.', $attempt)));
        $this->source->onReceive = function (ScriptedSource $source): void {
            if (12 === count($this->processor->attempts)) {
                $this->consumer->stop();
            }
        };

        $this->consumer->run();

        self::assertSame([], $this->source->commits);
        $span = $this->spans->spans()[0] ?? self::fail('No span was recorded.');
        self::assertSame([...range(1, Consumer::RECORDED_FAILURES), 12], self::attempts($span));
        self::assertSame(12, $span->getAttributes()->get(Consumer::FAILED_ATTEMPTS));
        self::assertSame(StatusCode::STATUS_ERROR, $span->getStatus()->getCode());
    }

    /**
     * @return iterable<string, array{Throwable}>
     */
    public static function transientFailures(): iterable
    {
        yield 'a failure the handler marks' => [new SampleOutage('Outage.')];
        yield 'a marked failure it wraps' => [new RuntimeException('Wrapped.', previous: new SampleOutage('Outage.'))];
        yield 'a lost database connection' => [new ConnectionException(self::driverException('08006'), null)];
        yield 'a deadlock' => [new DeadlockException(self::driverException('40P01'), null)];
    }

    #[DataProvider('transientFailures')]
    public function testATransientFailureIsRetriedPastTheAttemptsWithTheBackoffCapped(Throwable $failure): void
    {
        $this->source->add(Samples::record(0));
        $this->processor->outcomes = array_fill(0, 8, static fn(): never => throw $failure);
        $this->stopWhenDrained();
        $started = $this->milliseconds();

        $this->consumer->run();

        self::assertCount(9, $this->processor->attempts);
        self::assertSame([], $this->deadLetters->sent);
        self::assertSame(['audit.events.v1/0@0'], $this->source->commits);
        // 100, 200, 400, 800, then the cap of 1000 four times.
        self::assertGreaterThanOrEqual(5500, $this->milliseconds() - $started);
        self::assertLessThan(5500 + 8 * 50, $this->milliseconds() - $started);
    }

    public function testAnAttemptThatCannotReachTheDatabaseLogsTheLossOnceAndTheReturnOnce(): void
    {
        $record = Samples::record(0);
        $this->source->add($record, Samples::record(1));
        $this->processor->outcomes = array_fill(0, 8, self::unreachable(...));
        $this->stopWhenDrained();

        $this->consumer->run();

        self::assertSame([0, 0, 0, 0, 0, 0, 0, 0, 0, 1], $this->processor->offsets());
        self::assertSame(['audit.events.v1/0@0', 'audit.events.v1/0@1'], $this->source->commits);
        self::assertSame(8, $this->sum(ConsumerMetrics::RETRIED));
        self::assertSame([], $this->logger->messages('warning'));
        $losses = $this->records('error', 'The event consumer lost its database connection.');
        self::assertCount(1, $losses);
        self::assertSame(['type' => OutboxTable::TYPE, 'position' => $record->position()], array_intersect_key($losses[0]['context'], ['type' => true, 'position' => true]));
        self::assertInstanceOf(ConnectionException::class, $losses[0]['context']['exception'] ?? null);
        $returns = $this->records('info', 'The event consumer reconnected to its database after {seconds} s.');
        self::assertCount(1, $returns);
        // 100, 200, 400, 800, then the cap of 1000 four times.
        self::assertGreaterThanOrEqual(5.5, $returns[0]['context']['seconds'] ?? null);
        self::assertLessThan(5.9, $returns[0]['context']['seconds'] ?? null);
        self::assertSame($record->position(), $returns[0]['context']['position'] ?? null);
    }

    public function testAnOutageThatGoesOnIsRemindedOnceAMinute(): void
    {
        $this->source->add(Samples::record(0));
        $this->processor->outcomes = array_fill(0, 70, self::unreachable(...));
        $this->stopWhenDrained();

        $this->consumer->run();

        self::assertCount(1, $this->records('error', 'The event consumer lost its database connection.'));
        $reminders = $this->records('warning', 'The event consumer has been without its database connection for {seconds} s.');
        self::assertCount(1, $reminders);
        self::assertGreaterThanOrEqual(60.0, $reminders[0]['context']['seconds'] ?? null);
        self::assertLessThan(62.0, $reminders[0]['context']['seconds'] ?? null);
        self::assertInstanceOf(ConnectionException::class, $reminders[0]['context']['exception'] ?? null);
        self::assertCount(1, $this->records('info', 'The event consumer reconnected to its database after {seconds} s.'));
        self::assertSame(['audit.events.v1/0@0'], $this->source->commits);
    }

    public function testAFailureThatReachedTheDatabaseEndsTheOutageAndKeepsItsWarning(): void
    {
        $this->source->add(Samples::record(0));
        $this->processor->outcomes = [
            self::unreachable(...),
            self::unreachable(...),
            static fn(): never => throw new DeadlockException(self::driverException('40P01'), null),
        ];
        $this->stopWhenDrained();

        $this->consumer->run();

        self::assertSame([0, 0, 0, 0], $this->processor->offsets());
        self::assertSame([
            ['error', 'The event consumer lost its database connection.'],
            ['info', 'The event consumer reconnected to its database after {seconds} s.'],
            ['warning', 'The handler of {type} failed on attempt {attempt} of the event {event_id}; it runs again in {delay} ms.'],
        ], array_values(array_filter(
            array_map(static fn(array $record): array => [$record['level'], $record['message']], $this->logger->records),
            static fn(array $record): bool => in_array($record[0], ['error', 'warning'], true) || str_contains($record[1], 'database'),
        )));
    }

    public function testAnUnprocessableEventAfterAnOutageEndsIt(): void
    {
        $this->source->add(Samples::record(0));
        $this->processor->outcomes = [
            self::unreachable(...),
            self::unreachable(...),
            static fn(): never => throw new UnprocessableEvent('Refused.'),
        ];
        $this->stopWhenDrained();

        $this->consumer->run();

        self::assertSame(['The event consumer lost its database connection.'], $this->logger->messages('error'));
        self::assertCount(1, $this->records('info', 'The event consumer reconnected to its database after {seconds} s.'));
        self::assertSame(DeadLetterReason::Unprocessable, ($this->deadLetters->sent[0]['letter'] ?? self::fail())->reason);
    }

    public function testAnOutageEndsWhenTheConsumerGivesItsRecordUp(): void
    {
        $this->source->add(Samples::record(0));
        $this->processor->outcomes = [self::unreachable(...), self::unreachable(...)];
        $rebalanced = false;
        $this->source->onReceive = function (ScriptedSource $source) use (&$rebalanced): void {
            if ($source->paused && !$rebalanced) {
                $rebalanced = true;
                $source->rebalance();
                $this->clock->sleep(7200);
                $source->add(Samples::record(1));
            } elseif ([] === $source->records && !$source->paused) {
                $this->consumer->stop();
            }
        };

        $this->consumer->run();

        self::assertSame([0, 1, 1], $this->processor->offsets());
        self::assertSame(['The event consumer lost its database connection.', 'The event consumer lost its database connection.'], $this->logger->messages('error'));
        self::assertSame([], $this->logger->messages('warning'));
        $returns = $this->records('info', 'The event consumer reconnected to its database after {seconds} s.');
        self::assertCount(1, $returns);
        self::assertLessThan(1.0, $returns[0]['context']['seconds'] ?? null);
        self::assertSame(['audit.events.v1/0@1'], $this->source->commits);
    }

    public function testAnUnprocessableEventIsDeadLetteredAtOnce(): void
    {
        $this->source->add(Samples::record(0));
        $this->processor->outcomes[] = static fn(): never => throw new UnprocessableEvent('Refused.');
        $this->stopWhenDrained();

        $this->consumer->run();

        self::assertCount(1, $this->processor->attempts);
        $letter = $this->deadLetters->sent[0]['letter'] ?? self::fail();
        self::assertSame(DeadLetterReason::Unprocessable, $letter->reason);
        self::assertSame(UnprocessableEvent::class, $letter->error);
        self::assertSame(1, $letter->attempts);
        self::assertSame(['audit.events.v1/0@0'], $this->source->commits);
        $span = $this->spans->spans()[0] ?? self::fail('No span was recorded.');
        self::assertSame([1], self::attempts($span));
        self::assertSame(1, $span->getAttributes()->get(Consumer::FAILED_ATTEMPTS));
    }

    public function testTheProducerOfDeadLettersIsServedAtEveryPoll(): void
    {
        $this->source->add(Samples::record(0), Samples::record(1));
        $this->stopWhenDrained();

        $this->consumer->run();

        self::assertGreaterThanOrEqual(3, $this->source->receives);
        self::assertSame($this->source->receives, $this->deadLetters->polls);
    }

    public function testADeadLetterTheBrokerDidNotConfirmIsSentAgainBeforeTheRecordIsCommitted(): void
    {
        $this->source->add(Samples::raw(0, 'not json'));
        $this->deadLetters->failures = 2;
        $this->stopWhenDrained();

        $this->consumer->run();

        self::assertSame(3, $this->deadLetters->attempts);
        self::assertCount(1, $this->deadLetters->sent);
        self::assertSame(['audit.events.v1/0@0'], $this->source->commits);
        self::assertCount(2, $this->logger->messages('error'));
    }

    public function testAStopWhileAnEventIsHandledFinishesAndCommitsIt(): void
    {
        $this->source->add(Samples::record(0), Samples::record(1));
        $this->processor->outcomes[] = function (): ProcessOutcome {
            $this->consumer->stop();

            return ProcessOutcome::Handled;
        };

        $this->consumer->run();

        self::assertSame([0], $this->processor->offsets());
        self::assertSame(['audit.events.v1/0@0'], $this->source->commits);
        self::assertTrue($this->source->closed);
        self::assertContains('The event consumer stopped and left the group {group}.', $this->logger->messages('info'));
    }

    public function testAStopDuringARetryGivesTheRecordUpUncommitted(): void
    {
        $this->source->add(Samples::record(0));
        $this->processor->outcomes[] = self::failing(...);
        $this->source->onReceive = function (ScriptedSource $source): void {
            if ($source->paused) {
                $this->consumer->stop();
            }
        };

        $this->consumer->run();

        self::assertSame([0], $this->processor->offsets());
        self::assertSame([], $this->source->commits);
        self::assertSame(1, $this->source->resumes);
        self::assertTrue($this->source->closed);
    }

    public function testARecordWhosePartitionWentToAnotherMemberDuringARetryIsGivenUp(): void
    {
        $record = Samples::record(0);
        $this->source->add($record);
        $this->processor->outcomes[] = self::failing(...);
        $rebalanced = false;
        $this->source->onReceive = function (ScriptedSource $source) use ($record, &$rebalanced): void {
            if ($source->paused && !$rebalanced) {
                $rebalanced = true;
                $source->rebalance();
                $source->add($record);
            } elseif ([] === $source->records && !$source->paused) {
                $this->consumer->stop();
            }
        };

        $this->consumer->run();

        self::assertSame([0, 0], $this->processor->offsets());
        self::assertSame(['audit.events.v1/0@0'], $this->source->commits);
        self::assertContains('The event consumer gave the event {event_id} up before it was processed; it is delivered again.', $this->logger->messages('info'));
    }

    public function testAnOffsetTheBrokerRefusesIsLoggedAndTheConsumerGoesOn(): void
    {
        $this->source->add(Samples::record(0), Samples::record(1));
        $this->source->refusedCommits[0] = true;
        $this->stopWhenDrained();

        $this->consumer->run();

        self::assertSame([0, 1], $this->processor->offsets());
        self::assertSame(['audit.events.v1/0@1'], $this->source->commits);
        self::assertContains('The offset after {position} is not committed; the record is delivered again and the inbox absorbs it.', $this->logger->messages('warning'));
    }

    public function testTheInboxIsPrunedPastItsRetentionABatchAtATime(): void
    {
        $now = $this->clock->now();
        $this->inbox->rows = [$now->modify('-40 days'), $now->modify('-31 days'), $now->modify('-30 days -1 second'), $now->modify('-29 days'), $now];
        $this->source->onReceive = function (ScriptedSource $source): void {
            if ($source->receives >= 3) {
                $this->consumer->stop();
            }
        };

        $this->consumer->run();

        self::assertEquals([$now->modify('-29 days'), $now], $this->inbox->rows);
        self::assertSame([2, 2], array_column($this->inbox->prunings, 'limit'));
        foreach ($this->inbox->prunings as $pruning) {
            self::assertEqualsWithDelta($now->modify('-30 days')->getTimestamp(), $pruning['before']->getTimestamp(), 1);
        }
        self::assertSame(['The event consumer deleted {count} inbox rows processed before {before}.', 'The event consumer deleted {count} inbox rows processed before {before}.'], array_values(array_filter($this->logger->messages('info'), static fn(string $message): bool => str_contains($message, 'inbox'))));
    }

    public function testAPruningThatFailsIsLoggedAndTriedAgainAfterTheInterval(): void
    {
        $this->inbox->down = new ConnectionException(self::driverException('08006'), null);
        $this->source->onReceive = function (): void {
            $this->clock->sleep(30);
            if ($this->clock->now() >= new DateTimeImmutable('2026-12-15 10:01:30')) {
                $this->consumer->stop();
            }
        };

        $this->consumer->run();

        self::assertCount(2, $this->inbox->prunings);
        self::assertContains('The event consumer could not prune its inbox.', $this->logger->messages('warning'));
    }

    public function testTheLagOfEachPartitionIsExported(): void
    {
        $this->source->lag = [['topic' => OutboxTable::TOPIC, 'partition' => 0, 'records' => 3], ['topic' => OutboxTable::TOPIC, 'partition' => 2, 'records' => 0]];
        $this->source->onReceive = fn() => $this->consumer->stop();

        $this->consumer->run();

        self::assertSame([
            ['value' => 3, 'attributes' => ['messaging.consumer.group.name' => 'audit.ingest', 'messaging.destination.name' => OutboxTable::TOPIC, 'messaging.destination.partition.id' => '0']],
            ['value' => 0, 'attributes' => ['messaging.consumer.group.name' => 'audit.ingest', 'messaging.destination.name' => OutboxTable::TOPIC, 'messaging.destination.partition.id' => '2']],
        ], $this->metrics->points(ConsumerMetrics::LAG));
    }

    public function testAPartitionThatWentToAnotherMemberLeavesTheLag(): void
    {
        $this->source->lag = [['topic' => OutboxTable::TOPIC, 'partition' => 0, 'records' => 3], ['topic' => OutboxTable::TOPIC, 'partition' => 1, 'records' => 7]];
        $this->source->onReceive = function (ScriptedSource $source): void {
            if (1 === $source->receives) {
                self::assertCount(2, $this->metrics->points(ConsumerMetrics::LAG));
                $source->lag = [['topic' => OutboxTable::TOPIC, 'partition' => 0, 'records' => 0]];
                $this->clock->sleep(2);
            } else {
                $this->consumer->stop();
            }
        };

        $this->consumer->run();

        self::assertSame([
            ['value' => 0, 'attributes' => ['messaging.consumer.group.name' => 'audit.ingest', 'messaging.destination.name' => OutboxTable::TOPIC, 'messaging.destination.partition.id' => '0']],
        ], $this->metrics->points(ConsumerMetrics::LAG));
    }

    /**
     * The attempts of the exception events of a span.
     *
     * @return list<mixed>
     */
    private static function attempts(SpanDataInterface $span): array
    {
        return array_map(static fn(EventInterface $event): mixed => $event->getAttributes()->get(Consumer::ATTEMPT), $span->getEvents());
    }

    private static function outage(ConsumedEvent $event, int $attempt): never
    {
        throw new SampleOutage(sprintf('Attempt %d of %s meets an outage.', $attempt, $event->type));
    }

    private static function failing(ConsumedEvent $event, int $attempt): never
    {
        throw new RuntimeException(sprintf('Attempt %d of %s fails.', $attempt, $event->type));
    }

    private static function unreachable(): never
    {
        throw new ConnectionException(self::driverException('08006'), null);
    }

    private static function driverException(string $state): AbstractException
    {
        return new class ('The database failed.', $state) extends AbstractException {};
    }

    private function stopWhenDrained(): void
    {
        $this->source->onReceive = function (ScriptedSource $source): void {
            if ([] === $source->records && !$source->paused) {
                $this->consumer->stop();
            }
        };
    }

    /**
     * @return list<array{level: mixed, message: string, context: array<mixed>}>
     */
    private function records(string $level, string $message): array
    {
        return array_values(array_filter($this->logger->records, static fn(array $record): bool => $level === $record['level'] && $message === $record['message']));
    }

    private function sum(string $metric): int
    {
        $sum = 0;
        foreach ($this->metrics->points($metric) as $point) {
            $sum += (int) $point['value'];
        }

        return $sum;
    }

    private function milliseconds(): int
    {
        $now = $this->clock->now();

        return $now->getTimestamp() * 1000 + (int) $now->format('v');
    }
}
