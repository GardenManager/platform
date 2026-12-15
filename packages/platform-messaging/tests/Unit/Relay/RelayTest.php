<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Tests\Unit\Relay;

use DateTimeImmutable;
use Doctrine\DBAL\Exception as DbalException;
use GardenManager\Platform\Messaging\Relay\Relay;
use GardenManager\Platform\Messaging\Relay\RelayMetrics;
use GardenManager\Platform\Messaging\Relay\RelayOptions;
use GardenManager\Platform\Messaging\Tests\Fixture\Relay\InMemoryOutbox;
use GardenManager\Platform\Messaging\Tests\Fixture\Relay\RecordingLogger;
use GardenManager\Platform\Messaging\Tests\Fixture\Relay\ScriptedLock;
use GardenManager\Platform\Messaging\Tests\Fixture\Relay\ScriptedPublisher;
use GardenManager\Platform\Observability\Testing\RecordedMetrics;
use OpenTelemetry\API\Globals;
use PHPUnit\Framework\Attributes\CoversClass;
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
    private Relay $relay;

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-12-15 10:00:00');
        $this->lock = new ScriptedLock();
        $this->outbox = new InMemoryOutbox();
        $this->publisher = new ScriptedPublisher($this->clock);
        $this->logger = new RecordingLogger();
        $this->metrics = RecordedMetrics::start();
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
        $this->outbox->add(1, $this->clock->now());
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

    private function seconds(DateTimeImmutable $from, DateTimeImmutable $to): float
    {
        return (float) $to->format('U.u') - (float) $from->format('U.u');
    }
}
