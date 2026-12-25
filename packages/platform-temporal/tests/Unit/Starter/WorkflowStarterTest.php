<?php

declare(strict_types=1);

namespace GardenManager\Platform\Temporal\Tests\Unit\Starter;

use DateTimeImmutable;
use Doctrine\DBAL\Exception\InvalidArgumentException as DatabaseFailure;
use GardenManager\Platform\Observability\Testing\RecordedMetrics;
use GardenManager\Platform\Observability\Testing\RecordedSpans;
use GardenManager\Platform\Temporal\Metrics\ReportedMetrics;
use GardenManager\Platform\Temporal\Starter\PendingStart;
use GardenManager\Platform\Temporal\Starter\ServiceUnavailable;
use GardenManager\Platform\Temporal\Starter\StarterMetrics;
use GardenManager\Platform\Temporal\Starter\StarterOptions;
use GardenManager\Platform\Temporal\Starter\StartRefused;
use GardenManager\Platform\Temporal\Starter\WorkflowStarter;
use GardenManager\Platform\Temporal\Tests\Fixture\RecordingLogger;
use GardenManager\Platform\Temporal\Tests\Fixture\ScriptedLock;
use GardenManager\Platform\Temporal\Tests\Fixture\ScriptedStarts;
use GardenManager\Platform\Temporal\Tests\Fixture\ScriptedWorkflows;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Clock\MockClock;

#[CoversClass(WorkflowStarter::class)]
#[CoversClass(StarterOptions::class)]
#[CoversClass(StarterMetrics::class)]
final class WorkflowStarterTest extends TestCase
{
    private MockClock $clock;
    private ScriptedLock $lock;
    private ScriptedStarts $starts;
    private ScriptedWorkflows $workflows;
    private RecordingLogger $logger;
    private RecordedMetrics $metrics;
    private RecordedSpans $spans;
    private WorkflowStarter $starter;

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-12-25 10:00:00');
        $this->lock = new ScriptedLock();
        $this->starts = new ScriptedStarts($this->clock->now());
        $this->workflows = new ScriptedWorkflows($this->clock);
        $this->logger = new RecordingLogger();
        $this->metrics = RecordedMetrics::start();
        $this->spans = RecordedSpans::start();
        $this->starter = new WorkflowStarter(
            $this->lock,
            $this->starts,
            $this->workflows,
            new StarterMetrics(Globals::meterProvider()),
            $this->clock,
            $this->logger,
            new StarterOptions(batchSize: 2, maxBackoff: 4000, metricsInterval: 1000),
        );
    }

    protected function tearDown(): void
    {
        $this->spans->stop();
        $this->metrics->stop();
    }

    public function testItStartsEveryWorkflowOnceAndRemovesTheRepeatedStartsToo(): void
    {
        foreach ([1 => 'provisioning/a', 2 => 'provisioning/b', 3 => 'provisioning/a'] as $position => $id) {
            $this->starts->add($position, $id);
        }

        $this->runFor(1);

        self::assertSame(['provisioning/a', 'provisioning/b', 'provisioning/a'], array_column($this->workflows->attempts, 0));
        self::assertSame([], $this->starts->pending);
        self::assertSame([
            'info: The workflow starter took the leader lock.',
            'info: The workflow provisioning/a started.',
            'info: The workflow provisioning/b started.',
            'info: The workflow provisioning/a was started before.',
            'info: The workflow starter stopped and released the leader lock.',
        ], $this->logger->lines);
        self::assertSame(1, $this->metrics->values(StarterMetrics::LEADER)[0] ?? null);
        self::assertSame(0, $this->metrics->last(StarterMetrics::LEADER));
    }

    public function testARefusedStartWaitsAloneTwiceAsLongEachTime(): void
    {
        $this->starts->add(1, 'provisioning/refused');
        $this->starts->add(2, 'provisioning/other');
        $this->workflows->answer = static function (PendingStart $start): void {
            if ('provisioning/refused' === $start->workflowId) {
                throw new StartRefused('INVALID_ARGUMENT', new RuntimeException('No task queue.'));
            }
        };

        $this->runFor(16);

        self::assertSame(['provisioning/refused', '10:00:00'], $this->workflows->attempts[0] ?? null);
        self::assertSame(['provisioning/other', '10:00:00'], $this->workflows->attempts[1] ?? null);
        self::assertSame(['10:00:00', '10:00:01', '10:00:03', '10:00:07', '10:00:11', '10:00:15'], $this->attemptsOf('provisioning/refused'));
        self::assertSame([1], array_keys($this->starts->pending));
        self::assertSame(['INVALID_ARGUMENT'], array_values(array_unique($this->starts->reasons)));
        self::assertContains('error: Temporal did not start the workflow provisioning/refused: INVALID_ARGUMENT. The next attempt is in 1 s.', $this->logger->lines);
    }

    public function testRefusedStartsFillNoBatch(): void
    {
        foreach ([1, 2, 3, 4] as $position) {
            $this->starts->add($position, 'provisioning/refused-' . $position);
        }
        $this->starts->add(5, 'provisioning/last');
        $this->workflows->answer = static function (PendingStart $start): void {
            if ('provisioning/last' !== $start->workflowId) {
                throw new StartRefused('INVALID_ARGUMENT', new RuntimeException('No task queue.'));
            }
        };

        $this->runFor(1);

        self::assertSame(['10:00:00'], $this->attemptsOf('provisioning/last'));
    }

    public function testWhileTemporalIsAwayItTriesOneStartPerRetryDelayAndLogsTheLossOnce(): void
    {
        $this->starts->add(1, 'provisioning/a');
        $this->starts->add(2, 'provisioning/b');
        $this->workflows->answer = static function (PendingStart $start, DateTimeImmutable $now): void {
            if ($now->format('H:i:s') < '10:01:05') {
                throw new ServiceUnavailable('No connection.');
            }
        };

        $this->runFor(70);

        self::assertCount(67, $this->workflows->attempts);
        self::assertSame(['10:00:00', '10:00:02', '10:00:04'], array_slice($this->attemptsOf('provisioning/a'), 0, 3));
        self::assertSame(['10:00:01', '10:00:03', '10:00:05'], array_slice($this->attemptsOf('provisioning/b'), 0, 3));
        self::assertSame([], $this->starts->pending);
        self::assertSame([], $this->starts->reasons);
        self::assertSame([
            'info: The workflow starter took the leader lock.',
            'error: The workflow starter lost its connection to Temporal.',
            'warning: The workflow starter has been without its connection to Temporal for 60 s.',
            'info: The workflow starter reached Temporal again after 65 s.',
            'info: The workflow provisioning/b started.',
            'info: The workflow provisioning/a started.',
            'info: The workflow starter stopped and released the leader lock.',
        ], $this->logger->lines);
        self::assertContains(2, $this->metrics->values(StarterMetrics::PENDING));
        self::assertGreaterThanOrEqual(64, max(0, ...$this->metrics->values(StarterMetrics::LAG)));
        self::assertSame(0, $this->metrics->last(StarterMetrics::PENDING));
    }

    public function testAStartThatAloneGetsNoAnswerHoldsNoOtherUp(): void
    {
        foreach ([1 => 'provisioning/silent-1', 2 => 'provisioning/silent-2', 3 => 'provisioning/a', 4 => 'provisioning/b'] as $position => $id) {
            $this->starts->add($position, $id);
        }
        $this->workflows->answer = static function (PendingStart $start): void {
            if (str_starts_with($start->workflowId, 'provisioning/silent')) {
                throw new ServiceUnavailable('No answer.');
            }
        };
        $starter = new WorkflowStarter($this->lock, $this->starts, $this->workflows, new StarterMetrics(Globals::meterProvider()), $this->clock, $this->logger, new StarterOptions(maxBackoff: 4000));

        $this->runFor(8, $starter);

        self::assertSame(['10:00:02'], $this->attemptsOf('provisioning/a'));
        self::assertSame(['10:00:02'], $this->attemptsOf('provisioning/b'));
        self::assertSame([1, 2], array_keys($this->starts->pending));
        self::assertContains('NO_ANSWER', $this->starts->reasons);
    }

    public function testAFailureOfTheDatabaseEndsTheLeadershipUntilItAnswersAgain(): void
    {
        $this->starts->add(1, 'provisioning/a');
        $this->starts->beforeRead = function (): void {
            if ($this->clock->now()->format('H:i:s') < '10:00:03') {
                throw new DatabaseFailure('No connection.');
            }
        };

        $this->runFor(5);

        self::assertSame(['10:00:03'], $this->attemptsOf('provisioning/a'));
        self::assertSame(3, $this->lock->losses);
        self::assertCount(1, array_keys($this->logger->lines, 'error: The workflow starter lost its connection to its database.', true));
    }

    public function testAFollowerStartsNothing(): void
    {
        $this->starts->add(1, 'provisioning/a');
        $this->lock->free = false;

        $this->runFor(3);

        self::assertSame([], $this->workflows->attempts);
        self::assertGreaterThan(2, $this->lock->attempts);
        self::assertSame([], $this->logger->lines);
    }

    public function testEachAttemptIsASpanInTheTraceOfTheCommand(): void
    {
        $this->starts->add(1, 'provisioning/a');
        $failures = 1;
        $this->workflows->answer = static function () use (&$failures): void {
            if ($failures-- > 0) {
                throw new ServiceUnavailable('No connection.');
            }
        };

        $this->runFor(2);

        $spans = $this->spans->spans();
        self::assertCount(2, $spans);
        foreach ($spans as $span) {
            self::assertSame('start provisioning', $span->getName());
            self::assertSame(SpanKind::KIND_PRODUCER, $span->getKind());
            self::assertSame(ScriptedStarts::TRACE_ID, $span->getTraceId());
            self::assertSame(ScriptedStarts::PARENT_ID, $span->getParentSpanId());
            self::assertSame(['temporal.workflow.type' => 'provisioning', 'temporal.workflow.id' => 'provisioning/a', 'tenant_id' => ScriptedStarts::TENANT_ID], $span->getAttributes()->toArray());
        }
        self::assertSame([StatusCode::STATUS_ERROR, StatusCode::STATUS_UNSET], array_map(static fn($span): string => $span->getStatus()->getCode(), $spans));
    }

    public function testItRecordsTheMetricsOfTheServiceUnlessTheDatabaseIsAway(): void
    {
        $reported = new class implements ReportedMetrics {
            /** @var list<string> */
            public array $times = [];

            public function record(DateTimeImmutable $now): void
            {
                $this->times[] = $now->format('H:i:s');
                if (2 === count($this->times)) {
                    throw new DatabaseFailure('The database went away.');
                }
            }
        };
        $starter = new WorkflowStarter($this->lock, $this->starts, $this->workflows, new StarterMetrics(Globals::meterProvider()), $this->clock, $this->logger, new StarterOptions(metricsInterval: 1000), [$reported]);

        $this->runFor(3, $starter);

        self::assertSame(['10:00:00', '10:00:01', '10:00:01', '10:00:02'], array_slice($reported->times, 0, 4));
        self::assertSame([
            'info: The workflow starter took the leader lock.',
            'error: The workflow starter lost its connection to its database.',
            'info: The workflow starter reached its database again after 0.3 s.',
            'info: The workflow starter took the leader lock.',
            'info: The workflow starter stopped and released the leader lock.',
        ], $this->logger->lines);
    }

    /**
     * Runs the starter until the clock has passed $seconds.
     */
    private function runFor(int $seconds, ?WorkflowStarter $starter = null): void
    {
        $end = $this->clock->now()->modify(sprintf('+%d seconds', $seconds));
        $clock = $this->clock;
        $starter ??= $this->starter;
        $before = $this->starts->beforeRead;
        $stop = static function () use ($clock, $end, $starter): void {
            if ($clock->now() >= $end) {
                $starter->stop();
            }
        };
        $this->starts->beforeRead = static function () use ($stop, $before): void {
            $stop();
            if (null !== $before) {
                $before();
            }
        };
        $this->lock->beforeAcquire = $stop;
        $starter->run();
    }

    /**
     * @return list<string> the times of the attempts of a workflow
     */
    private function attemptsOf(string $workflowId): array
    {
        return array_column(array_values(array_filter($this->workflows->attempts, static fn(array $attempt): bool => $attempt[0] === $workflowId)), 1);
    }
}
