<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Tests\Unit\Relay;

use Closure;
use DateTimeImmutable;
use Doctrine\DBAL\Exception as DbalException;
use GardenManager\Platform\Messaging\Relay\PublishFailed;
use GardenManager\Platform\Messaging\Relay\Relay;
use GardenManager\Platform\Messaging\Relay\RelayMetrics;
use GardenManager\Platform\Messaging\Relay\RelayOptions;
use GardenManager\Platform\Messaging\Tests\Fixture\Relay\InMemoryOutbox;
use GardenManager\Platform\Messaging\Tests\Fixture\Relay\RecordingLogger;
use GardenManager\Platform\Messaging\Tests\Fixture\Relay\ScriptedLock;
use GardenManager\Platform\Messaging\Tests\Fixture\Relay\ScriptedPublisher;
use GardenManager\Platform\Observability\Testing\RecordedMetrics;
use GardenManager\Platform\Observability\Testing\RecordedSpans;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Uid\Ulid;

#[CoversClass(Relay::class)]
final class RelayTest extends TestCase
{
    private MockClock $clock;
    private ScriptedLock $lock;
    private InMemoryOutbox $outbox;
    private ScriptedPublisher $publisher;
    private RecordingLogger $logger;
    private RecordedMetrics $metrics;
    private RecordedSpans $spans;
    private Relay $relay;

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-12-15 10:00:00');
        $this->lock = new ScriptedLock();
        $this->outbox = new InMemoryOutbox();
        $this->publisher = new ScriptedPublisher($this->clock);
        $this->logger = new RecordingLogger();
        $this->metrics = RecordedMetrics::start();
        $this->spans = RecordedSpans::start();
        $this->relay = new Relay(
            $this->lock,
            $this->outbox,
            $this->publisher,
            new RelayMetrics(Globals::meterProvider()),
            $this->clock,
            $this->logger,
            new RelayOptions(batchSize: 3, metricsInterval: 1000),
        );
    }

    protected function tearDown(): void
    {
        $this->spans->stop();
        $this->metrics->stop();
    }

    public function testTheLeaderPublishesInPositionOrderAndDeletesWhatTheBrokerConfirmed(): void
    {
        $created = $this->clock->now();
        foreach ([5, 2, 4, 1, 3] as $position) {
            $this->outbox->add($position, $created);
        }
        $this->stopWhenPublished();

        $this->relay->run();

        self::assertSame([1, 2, 3, 4, 5], $this->publisher->sent);
        self::assertSame([[1, 2, 3], [4, 5]], array_slice($this->outbox->reads, 0, 2));
        self::assertSame([1, 2, 3, 4, 5], $this->outbox->marked);
        self::assertSame([], $this->outbox->events);
        self::assertSame(1, $this->lock->releases);
        self::assertSame(1, $this->metrics->values(RelayMetrics::LEADER)[0] ?? null);
        self::assertSame(0, $this->metrics->last(RelayMetrics::LEADER));
        self::assertSame(['The outbox relay took the leader lock.', 'The outbox relay stopped and released the leader lock.'], $this->logger->messages('info'));
    }

    public function testEachEventIsSentInAProducerSpanOfTheTraceOfItsEvent(): void
    {
        $audit = $this->outbox->add(1, $this->clock->now(), topic: 'audit.events.v1');
        $identity = $this->outbox->add(2, $this->clock->now(), topic: 'identity.events.v1');
        $this->stopWhenPublished();

        $this->relay->run();

        $spans = $this->spans->spans();
        self::assertSame(['send audit.events.v1', 'send identity.events.v1'], array_map(static fn(SpanDataInterface $span): string => $span->getName(), $spans));
        foreach ([$audit, $identity] as $index => $event) {
            $span = $spans[$index] ?? null;
            self::assertNotNull($span);
            self::assertSame(SpanKind::KIND_PRODUCER, $span->getKind());
            self::assertSame(InMemoryOutbox::TRACE_ID, $span->getTraceId());
            self::assertSame(InMemoryOutbox::PARENT_ID, $span->getParentSpanId());
            self::assertSame(StatusCode::STATUS_UNSET, $span->getStatus()->getCode());
            $id = Ulid::fromString($event->id)->toBase32();
            self::assertSame([
                'messaging.system' => 'kafka',
                'messaging.operation.type' => 'send',
                'messaging.operation.name' => 'send',
                'messaging.destination.name' => $event->topic,
                'messaging.kafka.message.key' => $event->key,
                'messaging.message.id' => $id,
                'cloudevents.event_id' => $id,
            ], $span->getAttributes()->toArray());
        }
    }

    public function testTheSpanOfAFailedReportOrARefusedSendEndsWithItsError(): void
    {
        $events = [];
        foreach ([1, 2, 3] as $position) {
            $events[$position] = Ulid::fromString($this->outbox->add($position, $this->clock->now())->id)->toBase32();
        }
        $this->publisher->errors[2] = RD_KAFKA_RESP_ERR_MSG_SIZE_TOO_LARGE;
        $this->publisher->refusals[3] = true;
        $this->stopWhenPublished();

        $this->relay->run();

        self::assertSame([
            [$events[1], StatusCode::STATUS_UNSET, ''],
            [$events[2], StatusCode::STATUS_ERROR, 'Broker: Message size too large'],
            [$events[2], StatusCode::STATUS_UNSET, ''],
            [$events[3], StatusCode::STATUS_ERROR, PublishFailed::class],
            [$events[3], StatusCode::STATUS_UNSET, ''],
        ], self::outcomes($this->spans->spans()));
        $refusal = $this->spans->spans()[3] ?? null;
        self::assertNotNull($refusal);
        self::assertSame(['exception'], array_map(static fn($event): string => $event->getName(), $refusal->getEvents()));
    }

    public function testTheSpansOfAbandonedEventsEndWithThePurge(): void
    {
        $first = $this->outbox->add(1, $this->clock->now());
        $second = $this->outbox->add(2, $this->clock->now());
        $this->publisher->down();
        $this->publisher->beforeWait = function (ScriptedPublisher $publisher): void {
            if (2 === count($publisher->sent)) {
                $this->relay->stop();
            }
        };

        $this->relay->run();

        self::assertSame([
            [Ulid::fromString($first->id)->toBase32(), StatusCode::STATUS_ERROR, 'Local: Purged in queue'],
            [Ulid::fromString($second->id)->toBase32(), StatusCode::STATUS_ERROR, 'Local: Purged in queue'],
        ], self::outcomes($this->spans->spans()));
    }

    public function testTheSpanOfASendWithoutAReportEndsWhenItsBatchFails(): void
    {
        $id = Ulid::fromString($this->outbox->add(1, $this->clock->now())->id)->toBase32();
        $this->publisher->down();
        $failures = 1;
        $this->publisher->beforeWait = function () use (&$failures): void {
            if ($failures-- > 0) {
                throw new class ('connection lost') extends RuntimeException implements DbalException {};
            }
            $this->relay->stop();
        };

        $this->relay->run();

        self::assertSame([
            [$id, StatusCode::STATUS_ERROR, 'No delivery report'],
            [$id, StatusCode::STATUS_ERROR, 'Local: Purged in queue'],
        ], self::outcomes($this->spans->spans()));
    }

    public function testTheSpanOfASendThatFailsOtherwiseEndsWithoutAReport(): void
    {
        $id = Ulid::fromString($this->outbox->add(1, $this->clock->now())->id)->toBase32();
        $this->publisher->beforeSend = static function (): void {
            throw new RuntimeException('The producer could not start.');
        };

        try {
            $this->relay->run();
            self::fail('The relay went on after its producer failed.');
        } catch (RuntimeException $exception) {
            self::assertSame('The producer could not start.', $exception->getMessage());
        }

        self::assertSame([[$id, StatusCode::STATUS_ERROR, 'No delivery report']], self::outcomes($this->spans->spans()));
    }

    public function testAFollowerPublishesNothingUntilItTakesTheLock(): void
    {
        $this->lock->free = false;
        $this->outbox->add(1, $this->clock->now());
        $this->outbox->beforeBacklog = function (): void {
            if ($this->lock->attempts >= 3) {
                $this->lock->free = true;
            }
        };
        $this->stopWhenPublished();

        $this->relay->run();

        self::assertGreaterThanOrEqual(4, $this->lock->attempts);
        self::assertSame([1], $this->publisher->sent);
        self::assertSame(0, $this->metrics->values(RelayMetrics::LEADER)[0] ?? null);
        self::assertContains(1, $this->metrics->values(RelayMetrics::LEADER));
    }

    public function testALeaderWithNothingToSendServesItsProducerAtEveryEmptyRead(): void
    {
        $this->outbox->beforeRead = function (InMemoryOutbox $outbox): void {
            if (count($outbox->reads) >= 3) {
                $this->relay->stop();
            }
        };

        $this->relay->run();

        self::assertSame([[], [], [], []], $this->outbox->reads);
        self::assertSame(4, $this->publisher->polls);
    }

    public function testAFailedReportEndsTheBatchAndTheEventIsSentAgainAfterARestart(): void
    {
        $aggregate = new Ulid();
        $events = [];
        foreach ([1, 2, 3] as $position) {
            $events[$position] = $this->outbox->add($position, $this->clock->now(), topic: 'identity.events.v1', aggregate: $aggregate);
        }
        $this->publisher->errors[2] = RD_KAFKA_RESP_ERR_MSG_SIZE_TOO_LARGE;
        $this->stopWhenPublished();

        $this->relay->run();

        self::assertSame([1, 2, 2, 3], $this->publisher->sent);
        self::assertSame([1, 2, 3], $this->outbox->marked);
        // One restart after the failure, one when the relay stops.
        self::assertSame(2, $this->publisher->restarts);
        self::assertSame([[
            'level' => 'warning',
            'message' => 'The broker confirmed {confirmed} of {sent} outbox events; the others stay unpublished.',
            'context' => [
                'confirmed' => 1,
                'sent' => 2,
                'errors' => ['Broker: Message size too large'],
                'abandoned' => false,
                'position' => 2,
                'event_id' => $events[2]->id,
                'topic' => 'identity.events.v1',
                'error' => 'Broker: Message size too large',
                'topics' => ['identity.events.v1'],
            ],
        ]], array_values(array_filter($this->logger->records, static fn(array $record): bool => 'warning' === $record['level'])));
    }

    public function testAWarningNamesTheFirstEventTheBrokerRefusedAndNotOneThatWasOnlyPurged(): void
    {
        $this->outbox->add(1, $this->clock->now(), topic: 'audit.events.v1');
        $refused = $this->outbox->add(2, $this->clock->now(), topic: 'identity.events.v1');
        $this->outbox->add(3, $this->clock->now(), topic: 'identity.events.v1');
        $this->publisher->errors = [1 => RD_KAFKA_RESP_ERR__PURGE_QUEUE, 2 => RD_KAFKA_RESP_ERR_MSG_SIZE_TOO_LARGE, 3 => RD_KAFKA_RESP_ERR_MSG_SIZE_TOO_LARGE];
        // The reports of the whole batch arrive together, as after a refused request and the purge that follows it.
        $this->publisher->down(100);
        $this->stopWhenPublished();

        $this->relay->run();

        self::assertSame([1, 2, 3, 1, 2, 3], $this->publisher->sent);
        self::assertSame([1, 2, 3], $this->outbox->marked);
        $warning = array_find($this->logger->records, static fn(array $record): bool => 'warning' === $record['level']);
        self::assertNotNull($warning);
        self::assertSame([
            'confirmed' => 0,
            'sent' => 3,
            'errors' => ['Local: Purged in queue', 'Broker: Message size too large'],
            'position' => 2,
            'event_id' => $refused->id,
            'topic' => 'identity.events.v1',
            'error' => 'Broker: Message size too large',
            'topics' => ['identity.events.v1'],
        ], array_diff_key($warning['context'], ['abandoned' => true]));
    }

    public function testNothingIsMarkedWhileTheBrokerIsDownAndTheLagRises(): void
    {
        $this->outbox->add(1, $this->clock->now());
        $this->outbox->add(2, $this->clock->now());
        $this->publisher->down(30_000);
        $marks = [];
        $this->publisher->beforeWait = function () use (&$marks): void {
            $marks[] = count($this->outbox->marked);
        };
        $this->stopWhenPublished();

        $this->relay->run();

        self::assertGreaterThan(10, count($marks));
        self::assertSame([0], array_values(array_unique($marks)));
        self::assertSame([1, 2], $this->outbox->marked);
        $lags = $this->metrics->values(RelayMetrics::LAG);
        if ([] === $lags) {
            self::fail('No lag was exported.');
        }
        self::assertGreaterThanOrEqual(29.0, max($lags));
        $rising = array_slice($lags, 0, (int) array_search(max($lags), $lags, true) + 1);
        $sorted = $rising;
        sort($sorted);
        self::assertSame($sorted, $rising);
        self::assertSame(2, $this->metrics->values(RelayMetrics::UNPUBLISHED)[2] ?? null);
        self::assertSame(0, $this->metrics->last(RelayMetrics::UNPUBLISHED));
    }

    public function testAStoppingRelayMarksWhatIsConfirmedWithinTheShutdownTimeout(): void
    {
        $this->outbox->add(1, $this->clock->now());
        $this->publisher->down(3_000);
        $this->publisher->beforeWait = function (): void {
            $this->relay->stop();
        };

        $this->relay->run();

        self::assertSame([1], $this->outbox->marked);
        self::assertSame(0, $this->publisher->abandoned);
        self::assertSame(1, $this->lock->releases);
    }

    public function testAStoppingRelayAbandonsWhatIsStillOutstandingAfterTheShutdownTimeout(): void
    {
        $started = $this->clock->now();
        $this->outbox->add(1, $started);
        $this->outbox->add(2, $started);
        $this->publisher->down();
        $this->publisher->beforeWait = function (ScriptedPublisher $publisher): void {
            if (2 === count($publisher->sent)) {
                $this->relay->stop();
            }
        };

        $this->relay->run();

        self::assertSame([1, 2], $this->publisher->sent);
        self::assertSame([], $this->outbox->marked);
        self::assertSame(2, $this->publisher->abandoned);
        self::assertSame(1, $this->lock->releases);
        self::assertGreaterThanOrEqual(10.0, $this->seconds($started, $this->clock->now()));
        self::assertLessThan(12.0, $this->seconds($started, $this->clock->now()));
    }

    public function testARelayThatLosesTheLockAbandonsItsBatchAndFollows(): void
    {
        $event = $this->outbox->add(1, $this->clock->now());
        $this->publisher->down();
        $this->publisher->beforeWait = function (): void {
            $this->lock->takeAway();
        };
        $this->outbox->beforeBacklog = function (): void {
            if (!$this->lock->held && $this->lock->attempts >= 3) {
                $this->relay->stop();
            }
        };

        $this->relay->run();

        self::assertSame([], $this->outbox->marked);
        self::assertSame(1, $this->publisher->abandoned);
        self::assertSame([[Ulid::fromString($event->id)->toBase32(), StatusCode::STATUS_ERROR, 'Local: Purged in queue']], self::outcomes($this->spans->spans()));
        self::assertContains('The outbox relay lost the leader lock.', $this->logger->messages('warning'));
        self::assertSame(0, $this->metrics->last(RelayMetrics::LEADER));
    }

    public function testADatabaseFailureMakesTheRelayResignAndTryAgain(): void
    {
        $this->outbox->add(1, $this->clock->now());
        $failures = 1;
        $this->outbox->beforeRead = static function () use (&$failures): void {
            if ($failures-- > 0) {
                throw new class ('connection lost') extends RuntimeException implements DbalException {};
            }
        };
        $this->stopWhenPublished();

        $this->relay->run();

        self::assertSame(1, $this->lock->losses);
        self::assertSame([1], $this->outbox->marked);
        self::assertSame(['The outbox relay lost its database connection.'], $this->logger->messages('error'));
        self::assertContains('The outbox relay reconnected to its database after {seconds} s.', $this->logger->messages('info'));
    }

    public function testALostDatabaseIsLoggedOnceAndItsReturnOnceWithTheTimeAway(): void
    {
        $this->outbox->add(1, $this->clock->now());
        $this->failDatabase(30_000, function (): bool {
            if ([1] !== $this->outbox->marked) {
                return false;
            }
            $this->outbox->add(2, $this->clock->now());

            return true;
        });
        $this->stopWhenPublished();

        $this->relay->run();

        self::assertSame([1, 2], $this->outbox->marked);
        self::assertSame(['The outbox relay lost its database connection.'], $this->logger->messages('error'));
        self::assertSame([], $this->logger->messages('warning'));
        $returns = $this->records('info', 'The outbox relay reconnected to its database after {seconds} s.');
        self::assertCount(1, $returns);
        $seconds = $returns[0]['context']['seconds'] ?? null;
        self::assertIsFloat($seconds);
        self::assertGreaterThanOrEqual(30.0, $seconds);
        self::assertLessThan(31.5, $seconds);
        self::assertGreaterThanOrEqual(25, $this->lock->attempts);
        $infos = $this->logger->messages('info');
        self::assertSame(['The outbox relay took the leader lock.', 'The outbox relay reconnected to its database after {seconds} s.', 'The outbox relay took the leader lock.', 'The outbox relay stopped and released the leader lock.'], $infos);
    }

    public function testAnOutageThatGoesOnIsRemindedOnceAMinuteWithItsLatestCause(): void
    {
        $this->failDatabase(150_000, $this->after(3_000));
        $this->stopWhenRecovered();

        $this->relay->run();

        $loss = $this->records('error', 'The outbox relay lost its database connection.');
        self::assertCount(1, $loss);
        $reminders = $this->records('warning', 'The outbox relay has been without its database connection for {seconds} s.');
        self::assertCount(2, $reminders);
        foreach ([60.0, 120.0] as $index => $after) {
            $seconds = $reminders[$index]['context']['seconds'] ?? null;
            self::assertIsFloat($seconds);
            self::assertGreaterThanOrEqual($after, $seconds);
            self::assertLessThan($after + 1.5, $seconds);
            $cause = $reminders[$index]['context']['exception'] ?? null;
            self::assertInstanceOf(DbalException::class, $cause);
            self::assertSame(sprintf('connection refused %d s into the outage', (int) $seconds), $cause->getMessage());
        }
        $cause = $loss[0]['context']['exception'] ?? null;
        self::assertInstanceOf(DbalException::class, $cause);
        self::assertSame('connection refused 0 s into the outage', $cause->getMessage());
        $returns = $this->records('info', 'The outbox relay reconnected to its database after {seconds} s.');
        self::assertCount(1, $returns);
        self::assertGreaterThanOrEqual(150.0, $returns[0]['context']['seconds'] ?? null);
    }

    public function testAFailedCheckOfTheLockIsTheLossOfTheDatabaseAndNotOfTheLock(): void
    {
        $this->failDatabase(5_000, fn(string $method): bool => 'held' === $method && $this->lock->attempts >= 1);
        $this->stopWhenRecovered();

        $this->relay->run();

        self::assertSame(['The outbox relay lost its database connection.'], $this->logger->messages('error'));
        self::assertSame([], $this->logger->messages('warning'));
        self::assertCount(1, $this->records('info', 'The outbox relay reconnected to its database after {seconds} s.'));
    }

    #[TestWith(['backlog'])]
    #[TestWith(['pending'])]
    public function testAnOutboxThatFailsWhileTheLockAnswersIsOneOutage(string $read): void
    {
        $this->failDatabase(70_000, $this->after(2_000), [$read]);
        $this->stopWhenRecovered();

        $this->relay->run();

        self::assertSame(['The outbox relay lost its database connection.'], $this->logger->messages('error'));
        self::assertSame(['The outbox relay has been without its database connection for {seconds} s.'], $this->logger->messages('warning'));
        self::assertSame(['The outbox relay took the leader lock.', 'The outbox relay reconnected to its database after {seconds} s.', 'The outbox relay took the leader lock.', 'The outbox relay stopped and released the leader lock.'], $this->logger->messages('info'));
        self::assertGreaterThanOrEqual(60, $this->lock->attempts);
    }

    public function testResetForgetsAnOutageSoThatTheNextRunLogsItsOwnLoss(): void
    {
        $this->failDatabase(60_000, static fn(): bool => true);
        $stop = $this->after(5_000);
        $fail = $this->lock->beforeQuery;
        $this->lock->beforeQuery = function (string $method) use ($fail, $stop): void {
            if ($stop()) {
                $this->relay->stop();
            }
            if (null !== $fail) {
                $fail($method);
            }
        };
        $this->relay->run();
        $this->relay->reset();
        $this->clock->sleep(3600);
        $this->failDatabase(10_000, static fn(): bool => true);
        $this->stopWhenRecovered();

        $this->relay->run();

        self::assertSame(['The outbox relay lost its database connection.', 'The outbox relay lost its database connection.'], $this->logger->messages('error'));
        self::assertSame([], $this->logger->messages('warning'));
        $returns = $this->records('info', 'The outbox relay reconnected to its database after {seconds} s.');
        self::assertCount(1, $returns);
        self::assertGreaterThanOrEqual(10.0, $returns[0]['context']['seconds'] ?? null);
        self::assertLessThan(11.5, $returns[0]['context']['seconds'] ?? null);
    }

    public function testTheGaugesTellTheOutageAndTheLagRisesFromTheBacklogReadLast(): void
    {
        $this->lock->free = false;
        $this->outbox->add(1, $this->clock->now());
        $this->failDatabase(30_000, fn(): bool => $this->lock->attempts >= 5);
        $this->stopWhenRecovered();

        $this->relay->run();

        $lags = $this->metrics->values(RelayMetrics::LAG);
        $outage = array_values(array_filter($lags, static fn(float|int $lag): bool => $lag >= 3.0));
        self::assertGreaterThanOrEqual(25, count($outage));
        $sorted = $outage;
        sort($sorted);
        self::assertSame($sorted, $outage);
        self::assertGreaterThanOrEqual(32.0, max($outage));
        self::assertSame([1], array_values(array_unique($this->metrics->values(RelayMetrics::UNPUBLISHED))));
        self::assertSame([0], array_values(array_unique($this->metrics->values(RelayMetrics::LEADER))));
        self::assertSame(['The outbox relay lost its database connection.'], $this->logger->messages('error'));
        self::assertCount(1, $this->records('info', 'The outbox relay reconnected to its database after {seconds} s.'));
    }

    public function testALeaderExportsThatItNoLongerLeadsWhileItsDatabaseIsAway(): void
    {
        $this->failDatabase(30_000, $this->after(2_500));
        $this->stopWhenRecovered();

        $this->relay->run();

        $flags = $this->metrics->values(RelayMetrics::LEADER);
        $first = array_search(0, $flags, true);
        self::assertIsInt($first);
        self::assertSame(1, $flags[0]);
        self::assertGreaterThanOrEqual(25, count(array_filter(array_slice($flags, $first), static fn(float|int $flag): bool => 0 === $flag)));
        self::assertSame([0.0], array_values(array_unique($this->metrics->values(RelayMetrics::LAG))));
    }

    public function testAnEventTheProducerRefusesStaysUnpublishedUntilItIsAccepted(): void
    {
        $events = [];
        foreach ([1, 2, 3] as $position) {
            $events[$position] = $this->outbox->add($position, $this->clock->now());
        }
        $this->publisher->refusals[2] = true;
        $this->stopWhenPublished();

        $this->relay->run();

        self::assertSame([1, 2, 3], $this->publisher->sent);
        self::assertSame([1, 2, 3], $this->outbox->marked);
        self::assertSame(['The Kafka producer refused an outbox event.'], $this->logger->messages('error'));
        $refusal = array_find($this->logger->records, static fn(array $record): bool => 'error' === $record['level']);
        self::assertNotNull($refusal);
        self::assertSame(['position' => 2, 'event_id' => $events[2]->id, 'topic' => 'audit.events.v1'], array_diff_key($refusal['context'], ['exception' => true]));
    }

    public function testResetLetsTheRelayRunAgain(): void
    {
        $this->outbox->add(1, $this->clock->now());
        $this->relay->stop();
        $this->relay->run();
        self::assertSame([], $this->publisher->sent);

        $this->relay->reset();
        $this->stopWhenPublished();
        $this->relay->run();

        self::assertSame([1], $this->publisher->sent);
    }

    /**
     * Fails the queries of the lock and the outbox that $methods names for $milliseconds from the first one at which
     * $begins returns true, with a cause that names the second of the outage.
     *
     * @param Closure(string): bool $begins  takes the name of the method about to query
     * @param list<string>          $methods of acquire, held, backlog and pending
     */
    private function failDatabase(int $milliseconds, Closure $begins, array $methods = ['acquire', 'held', 'backlog', 'pending']): void
    {
        $since = null;
        $fail = function (string $method) use (&$since, $milliseconds, $begins, $methods): void {
            if (!in_array($method, $methods, true)) {
                return;
            }
            $now = $this->milliseconds();
            if (null === $since && $begins($method)) {
                $since = $now;
            }
            if (null !== $since && $now < $since + $milliseconds) {
                throw new class (sprintf('connection refused %d s into the outage', intdiv($now - $since, 1000))) extends RuntimeException implements DbalException {};
            }
        };
        $this->lock->beforeQuery = $fail;
        $this->outbox->beforeBacklog = static fn() => $fail('backlog');
        $previous = $this->outbox->beforeRead;
        $this->outbox->beforeRead = static function (InMemoryOutbox $outbox) use ($fail, $previous): void {
            $fail('pending');
            if (null !== $previous) {
                $previous($outbox);
            }
        };
    }

    /**
     * @return Closure(): bool true from $milliseconds after now on
     */
    private function after(int $milliseconds): Closure
    {
        $from = $this->milliseconds() + $milliseconds;

        return fn(): bool => $this->milliseconds() >= $from;
    }

    private function stopWhenRecovered(): void
    {
        $previous = $this->outbox->beforeBacklog;
        $this->outbox->beforeBacklog = function () use ($previous): void {
            if ([] !== $this->records('info', 'The outbox relay reconnected to its database after {seconds} s.')) {
                $this->relay->stop();
            }
            if (null !== $previous) {
                $previous();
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

    private function milliseconds(): int
    {
        $now = $this->clock->now();

        return $now->getTimestamp() * 1000 + (int) $now->format('v');
    }

    private function stopWhenPublished(): void
    {
        $previous = $this->outbox->beforeRead;
        $this->outbox->beforeRead = function (InMemoryOutbox $outbox) use ($previous): void {
            if (null !== $previous) {
                $previous($outbox);
            }
            if ([] === $outbox->events) {
                $this->relay->stop();
            }
        };
    }

    /**
     * The event id, the status code and the status description of each span, in the order the spans ended.
     *
     * @param list<SpanDataInterface> $spans
     *
     * @return list<array{mixed, string, string}>
     */
    private static function outcomes(array $spans): array
    {
        return array_map(static fn(SpanDataInterface $span): array => [$span->getAttributes()->get('messaging.message.id'), $span->getStatus()->getCode(), $span->getStatus()->getDescription()], $spans);
    }

    private function seconds(DateTimeImmutable $from, DateTimeImmutable $to): float
    {
        return (float) $to->format('U.u') - (float) $from->format('U.u');
    }
}
