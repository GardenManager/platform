<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Tests\Unit\DeadLetter;

use Closure;
use DateTimeImmutable;
use GardenManager\Platform\Messaging\Consumer\DeadLetter;
use GardenManager\Platform\Messaging\Consumer\DeadLetterReason;
use GardenManager\Platform\Messaging\Consumer\Record;
use GardenManager\Platform\Messaging\DeadLetter\DeadLetterRecord;
use GardenManager\Platform\Messaging\DeadLetter\DeadLetterReplay;
use GardenManager\Platform\Messaging\DeadLetter\DeadLetterSelector;
use GardenManager\Platform\Messaging\DeadLetter\ReplayDecision;
use GardenManager\Platform\Messaging\DeadLetter\ReplayFailed;
use GardenManager\Platform\Messaging\DeadLetter\ReplayMetrics;
use GardenManager\Platform\Messaging\DeadLetter\ReplayOptions;
use GardenManager\Platform\Messaging\DeadLetter\ReplayReport;
use GardenManager\Platform\Messaging\Tests\Fixture\DeadLetter\InMemoryDeadLetterTopics;
use GardenManager\Platform\Messaging\Tests\Fixture\Relay\RecordingLogger;
use GardenManager\Platform\Observability\Testing\RecordedMetrics;
use OpenTelemetry\API\Globals;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(DeadLetterReplay::class)]
#[CoversClass(DeadLetterRecord::class)]
#[CoversClass(ReplayMetrics::class)]
#[CoversClass(ReplayReport::class)]
final class DeadLetterReplayTest extends TestCase
{
    private const string TOPIC = 'audit.events.v1';
    private const string DEAD_LETTERS = 'audit.events.v1.dlq';
    private const string GROUP = 'audit.entries';

    private InMemoryDeadLetterTopics $topics;
    private RecordingLogger $logger;
    private RecordedMetrics $metrics;
    private DeadLetterReplay $replay;

    protected function setUp(): void
    {
        $this->topics = new InMemoryDeadLetterTopics();
        $this->logger = new RecordingLogger();
        $this->metrics = RecordedMetrics::start();
        $this->replay = new DeadLetterReplay(
            $this->topics,
            $this->topics,
            new ReplayMetrics(Globals::meterProvider(), 'audit.replay'),
            $this->logger,
            new ReplayOptions(self::GROUP, [self::TOPIC]),
        );
    }

    protected function tearDown(): void
    {
        $this->metrics->stop();
    }

    public function testADeadLetterToReplayGoesBackToItsTopicAsTheOriginalRecordAndIsCommitted(): void
    {
        $original = self::original(0, 7, 'replay');
        $this->topics->deadLetter($original, self::letter());

        $report = $this->replay->run(self::selector(static fn(): ReplayDecision => ReplayDecision::Replay));

        self::assertEquals(new ReplayReport(replayed: 1), $report);
        self::assertSame([[
            'topic' => self::TOPIC,
            'key' => $original->key,
            'value' => $original->value,
            'headers' => $original->headers,
        ]], $this->topics->sent);
        self::assertSame([self::DEAD_LETTERS => [0 => 1]], $this->topics->committed);
        self::assertSame([['value' => 1, 'attributes' => ['messaging.consumer.group.name' => 'audit.replay', 'messaging.destination.name' => self::TOPIC]]], $this->metrics->points(ReplayMetrics::REPLAYED));
        self::assertSame(['The replay sent the dead letter at {position} back to {topic}.'], $this->logger->messages('notice'));
    }

    public function testADeadLetterToLeaveStaysAndIsCommitted(): void
    {
        $this->topics->deadLetter(self::original(0, 7, 'leave'), self::letter());

        $report = $this->replay->run(self::selector(static fn(): ReplayDecision => ReplayDecision::Leave));

        self::assertEquals(new ReplayReport(left: 1), $report);
        self::assertSame([], $this->topics->sent);
        self::assertSame([self::DEAD_LETTERS => [0 => 1]], $this->topics->committed);
        self::assertSame(1, $this->metrics->points(ReplayMetrics::LEFT)[0]['value'] ?? null);
        self::assertSame([], $this->metrics->points(ReplayMetrics::REPLAYED));
    }

    public function testTheProducerIsServedAtEveryDeadLetterRead(): void
    {
        $this->topics->deadLetter(self::original(0, 7, 'first'), self::letter());
        $this->topics->deadLetter(self::original(1, 8, 'second'), self::letter());

        $this->replay->run(self::selector(static fn(): ReplayDecision => ReplayDecision::Leave));

        self::assertSame(2, $this->topics->polls);
    }

    public function testADeadLetterToWaitHoldsItsPartitionUncommittedWhileTheOtherPartitionsGoOn(): void
    {
        $this->topics->deadLetter(self::original(0, 1, 'wait'), self::letter());
        $this->topics->deadLetter(self::original(0, 2, 'replay'), self::letter());
        $this->topics->deadLetter(self::original(1, 3, 'replay'), self::letter());
        $offered = [];
        $selector = self::selector(static function (DeadLetterRecord $letter) use (&$offered): ReplayDecision {
            $offered[] = $letter->record->position();

            return 'wait' === $letter->record->key ? ReplayDecision::Wait : ReplayDecision::Replay;
        });

        $report = $this->replay->run($selector);

        self::assertEquals(new ReplayReport(replayed: 1, waiting: 1), $report);
        self::assertSame(['audit.events.v1.dlq/0@0', 'audit.events.v1.dlq/1@0'], $offered);
        self::assertSame([self::DEAD_LETTERS => [1 => 1]], $this->topics->committed);
        self::assertSame(1, $this->metrics->points(ReplayMetrics::WAITING)[0]['value'] ?? null);
        self::assertSame(['The dead letter at {position} waits for a later run of the replay, which reads its partition no further meanwhile.'], $this->logger->messages('warning'));
    }

    public function testTheNextRunReadsFromTheCommittedOffsetsAndDecidesAgainOnWhatWaited(): void
    {
        $this->topics->deadLetter(self::original(0, 1, 'later'), self::letter());
        $this->topics->deadLetter(self::original(0, 2, 'replay'), self::letter());
        $later = ReplayDecision::Wait;
        $selector = self::selector(static function (DeadLetterRecord $letter) use (&$later): ReplayDecision {
            return 'later' === $letter->record->key ? $later : ReplayDecision::Replay;
        });

        $this->replay->run($selector);
        $later = ReplayDecision::Replay;
        $second = $this->replay->run($selector);
        $third = $this->replay->run($selector);

        self::assertEquals(new ReplayReport(replayed: 2), $second);
        self::assertEquals(new ReplayReport(), $third);
        self::assertSame(['later', 'replay'], array_column($this->topics->sent, 'key'));
        self::assertSame([self::DEAD_LETTERS => [0 => 2]], $this->topics->committed);
    }

    public function testOnlyADeadLetterThatTheConsumerWroteForTheTopicOfItsDeadLetterTopicReachesTheSelector(): void
    {
        $this->topics->deadLetter(self::original(0, 1, 'another group'), self::letter(group: 'audit.other'));
        $this->topics->add(new Record(self::DEAD_LETTERS, 0, 1, 'no dlq headers', '{}'));
        $this->topics->add(new Record(self::DEAD_LETTERS, 0, 2, 'another topic', '{}', ['dlq-topic' => 'identity.events.v1'] + self::letter()->headers(self::original(0, 3, 'another topic'))));
        $this->topics->deadLetter(self::original(0, 4, 'of the consumer'), self::letter());
        $offered = [];
        $selector = self::selector(static function (DeadLetterRecord $letter) use (&$offered): ReplayDecision {
            $offered[] = $letter->record->key;

            return ReplayDecision::Replay;
        });

        $report = $this->replay->run($selector);

        self::assertSame(['of the consumer'], $offered);
        self::assertEquals(new ReplayReport(replayed: 1, left: 3), $report);
        self::assertSame(['of the consumer'], array_column($this->topics->sent, 'key'));
        self::assertSame([self::DEAD_LETTERS => [0 => 4]], $this->topics->committed);
    }

    public function testASendTheBrokerDoesNotConfirmStopsTheRunBeforeItsCommitAndKeepsWhatCameBefore(): void
    {
        $this->topics->deadLetter(self::original(0, 1, 'first'), self::letter());
        $this->topics->deadLetter(self::original(0, 2, 'second'), self::letter());
        $failed = false;
        $selector = self::selector(function (DeadLetterRecord $letter) use (&$failed): ReplayDecision {
            if ('second' === $letter->record->key && !$failed) {
                $failed = true;
                $this->topics->failures = 1;
            }

            return ReplayDecision::Replay;
        });

        try {
            $this->replay->run($selector);
            self::fail('The run went on past a record the broker did not confirm.');
        } catch (ReplayFailed) {
        }

        self::assertSame(['first'], array_column($this->topics->sent, 'key'));
        self::assertSame([self::DEAD_LETTERS => [0 => 1]], $this->topics->committed);
        self::assertEquals(new ReplayReport(replayed: 1), $this->replay->run($selector));
        self::assertSame(['first', 'second'], array_column($this->topics->sent, 'key'));
    }

    public function testAStreamThatFailsToOpenIsClosedAndTheRunFails(): void
    {
        $this->topics->openFailure = 'The broker cannot give the dead-letter topic audit.events.v1.dlq.';

        try {
            $this->replay->run(self::selector(static fn(): ReplayDecision => ReplayDecision::Replay));
            self::fail('The run went on without its dead-letter topics.');
        } catch (ReplayFailed $failed) {
            self::assertSame('The broker cannot give the dead-letter topic audit.events.v1.dlq.', $failed->getMessage());
        }

        self::assertSame(1, $this->topics->closes);
    }

    private static function original(int $partition, int $offset, string $key): Record
    {
        return new Record(
            self::TOPIC,
            $partition,
            $offset,
            $key,
            sprintf('{"id":"%s"}', $key),
            ['content-type' => 'application/cloudevents+json; charset=UTF-8', 'traceparent' => '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01'],
        );
    }

    private static function letter(string $group = self::GROUP): DeadLetter
    {
        return new DeadLetter(DeadLetterReason::RetriesExhausted, \Doctrine\DBAL\Exception\DriverException::class, 'SQLSTATE[23514]: Check violation', 5, $group, new DateTimeImmutable('2026-12-17T10:00:00Z'));
    }

    /**
     * @param Closure(DeadLetterRecord): ReplayDecision $decide
     */
    private static function selector(Closure $decide): DeadLetterSelector
    {
        return new readonly class ($decide) implements DeadLetterSelector {
            /**
             * @param Closure(DeadLetterRecord): ReplayDecision $decide
             */
            public function __construct(private Closure $decide) {}

            public function select(DeadLetterRecord $letter): ReplayDecision
            {
                return ($this->decide)($letter);
            }
        };
    }
}
