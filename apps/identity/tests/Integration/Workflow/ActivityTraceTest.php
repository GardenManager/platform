<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Workflow;

use GardenManager\Identity\Tests\Fixture\Workflow\ActivityTasks;
use GardenManager\Platform\Observability\Testing\CapturedLog;
use GardenManager\Platform\Observability\Testing\RecordedMetrics;
use GardenManager\Platform\Observability\Testing\RecordedSpans;
use GardenManager\Platform\Temporal\Activity\StepFailed;
use GardenManager\Platform\Temporal\Trace\ActivityTraceInterceptor;
use GardenManager\Platform\Temporal\Trace\WorkflowMetrics;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Ulid;

/**
 * The spans, the metrics and the log lines of the activities of the worker of identity, whose workflow a request asked
 * for: the worker exports them after each activity.
 */
#[CoversClass(ActivityTraceInterceptor::class)]
final class ActivityTraceTest extends KernelTestCase
{
    private const string TRACE_ID = '4bf92f3577b34da6a3ce929d0e0e4736';
    private const string PARENT_ID = '00f067aa0ba902b7';
    private const string TRACEPARENT = '00-' . self::TRACE_ID . '-' . self::PARENT_ID . '-01';

    private RecordedSpans $spans;
    private RecordedMetrics $metrics;

    protected function setUp(): void
    {
        CapturedLog::clear();
        $this->spans = RecordedSpans::start();
        $this->metrics = RecordedMetrics::start();
    }

    protected function tearDown(): void
    {
        $this->metrics->stop();
        $this->spans->stop();
        parent::tearDown();
    }

    public function testAnActivityAndItsStatementsAreSpansOfTheTraceOfTheRequest(): void
    {
        [$tenant, $probe] = [new Ulid(), new Ulid()];
        $tasks = new ActivityTasks('identity');
        $tasks->addForTenant((string) $tenant, self::TRACEPARENT, 'start-probe.record', (string) $tenant, (string) $probe);

        $tasks->runIn(self::getContainer());

        self::assertSame([(string) $probe], $tasks->results());
        [$activity] = $this->activities();
        self::assertSame(['run start-probe.record', SpanKind::KIND_CONSUMER], [$activity->getName(), $activity->getKind()]);
        self::assertSame([self::TRACE_ID, self::PARENT_ID], [$activity->getTraceId(), $activity->getParentSpanId()]);
        self::assertSame([
            'temporal.workflow.type' => 'test',
            'temporal.workflow.id' => 'test',
            'temporal.workflow.run_id' => $tasks->run,
            'temporal.activity.type' => 'start-probe.record',
            'temporal.activity.id' => '1',
            'temporal.activity.attempt' => 1,
            'tenant_id' => (string) $tenant,
        ], $activity->getAttributes()->toArray());
        $spans = $this->spans->spans();
        self::assertSame([self::TRACE_ID], array_values(array_unique(array_map(static fn(SpanDataInterface $span): string => $span->getTraceId(), $spans))));
        $inserts = array_filter($spans, static fn(SpanDataInterface $span): bool => str_starts_with($span->getName(), 'INSERT outbox'));
        self::assertNotSame([], $inserts);
        foreach ($inserts as $insert) {
            self::assertTrue(self::isBelow($insert, $activity, $spans), 'An insert into the outbox is not below the span of the activity.');
        }
    }

    public function testEachAttemptIsASpanAndAFailedOneNamesTheClassOnly(): void
    {
        $tenant = (string) new Ulid();
        $tasks = new ActivityTasks('identity');
        $tasks->addForTenant($tenant, self::TRACEPARENT, 'transaction.leave-open', $tenant, true);
        $tasks->repeat();
        $tasks->repeat();
        $tasks->addForTenant($tenant, self::TRACEPARENT, 'transaction.settings', $tenant);

        $tasks->runIn(self::getContainer());

        $activities = $this->activities();
        self::assertSame(
            [['1', 1], ['1', 2], ['1', 3], ['2', 1]],
            array_map(static fn(SpanDataInterface $span): array => [$span->getAttributes()->get('temporal.activity.id'), $span->getAttributes()->get('temporal.activity.attempt')], $activities),
        );
        self::assertCount(4, array_unique(array_map(static fn(SpanDataInterface $span): string => $span->getSpanId(), $activities)));
        self::assertSame(
            [...array_fill(0, 3, [StatusCode::STATUS_ERROR, StepFailed::class]), [StatusCode::STATUS_UNSET, '']],
            array_map(static fn(SpanDataInterface $span): array => [$span->getStatus()->getCode(), $span->getStatus()->getDescription()], $activities),
        );
        self::assertStringNotContainsString('The activity fails', $this->spans->dump());
        self::assertSame([
            ['value' => 3, 'attributes' => ['temporal.workflow.type' => 'test', 'temporal.activity.type' => 'transaction.leave-open', 'outcome' => 'failed']],
            ['value' => 1, 'attributes' => ['temporal.workflow.type' => 'test', 'temporal.activity.type' => 'transaction.settings', 'outcome' => 'completed']],
        ], $this->metrics->points(WorkflowMetrics::ATTEMPTS));
    }

    public function testTheLinesOfAnActivityCarryItsTraceItsSpanAndItsTenant(): void
    {
        $tenant = (string) new Ulid();
        $tasks = new ActivityTasks('identity');
        $tasks->addForTenant($tenant, self::TRACEPARENT, 'tenant-provisioning.activate', $tenant, '0c275d7d-a690-5c05-880a-e5cb7243c36e', (string) new Ulid());

        $tasks->runIn(self::getContainer());

        $lines = array_values(array_filter(CapturedLog::records(), static fn(array $line): bool => 'warning' === ($line['level'] ?? null) && 'app' === ($line['channel'] ?? null)));
        [$line] = $lines + [[]];
        [$activity] = $this->activities();
        self::assertSame(
            ['trace_id' => self::TRACE_ID, 'span_id' => $activity->getSpanId(), 'tenant_id' => $tenant],
            array_intersect_key($line, ['trace_id' => 1, 'span_id' => 1, 'tenant_id' => 1]),
        );
    }

    /**
     * The spans of the activities, in the order they ran.
     *
     * @return non-empty-list<SpanDataInterface>
     */
    private function activities(): array
    {
        $activities = array_values(array_filter($this->spans->spans(), static fn(SpanDataInterface $span): bool => str_starts_with($span->getName(), 'run ')));
        self::assertNotSame([], $activities);

        return $activities;
    }

    /**
     * @param list<SpanDataInterface> $spans
     */
    private static function isBelow(SpanDataInterface $span, SpanDataInterface $ancestor, array $spans): bool
    {
        $parents = [];
        foreach ($spans as $other) {
            $parents[$other->getSpanId()] = $other->getParentSpanId();
        }
        for ($id = $span->getParentSpanId(); isset($parents[$id]); $id = $parents[$id]) {
            if ($id === $ancestor->getSpanId()) {
                return true;
            }
        }

        return false;
    }
}
