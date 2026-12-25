<?php

declare(strict_types=1);

namespace GardenManager\Platform\Temporal\Tests\Unit\Trace;

use GardenManager\Platform\Observability\Log\CorrelationProcessor;
use GardenManager\Platform\Observability\Log\NoTenant;
use GardenManager\Platform\Observability\Log\OtlpHandler;
use GardenManager\Platform\Observability\Log\SecurityTokenPrincipalId;
use GardenManager\Platform\Observability\Testing\RecordedLogs;
use GardenManager\Platform\Observability\Testing\RecordedMetrics;
use GardenManager\Platform\Observability\Testing\RecordedSpans;
use GardenManager\Platform\Observability\Trace\CurrentSpanTraceContext;
use GardenManager\Platform\Temporal\Tests\Fixture\ContinuedWorkflow;
use GardenManager\Platform\Temporal\Tests\Fixture\TracedActivity;
use GardenManager\Platform\Temporal\Tests\Fixture\TracedWorkflow;
use GardenManager\Platform\Temporal\Tests\Fixture\WorkflowTasks;
use GardenManager\Platform\Temporal\Trace\FlushingConnection;
use GardenManager\Platform\Temporal\Trace\TenantHeader;
use GardenManager\Platform\Temporal\Trace\TracedWorkerFactory;
use GardenManager\Platform\Temporal\Trace\TraceHeader;
use GardenManager\Platform\Temporal\Trace\WorkflowMetrics;
use GardenManager\Platform\Temporal\Trace\WorkflowRun;
use GardenManager\Platform\Temporal\Trace\WorkflowRuns;
use GardenManager\Platform\Temporal\Trace\WorkflowTenantId;
use GardenManager\Platform\Temporal\Trace\WorkflowTraceContext;
use GardenManager\Platform\Temporal\Trace\WorkflowTraceInterceptor;
use Monolog\Logger;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Trace\StatusCode;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Temporal\Exception\Failure\ApplicationFailure;
use Temporal\Exception\Failure\CanceledFailure;
use Temporal\Interceptor\SimplePipelineProvider;
use Temporal\Internal\Support\Facade;
use Temporal\Worker\Transport\RPCConnectionInterface;

#[CoversClass(WorkflowTraceInterceptor::class)]
#[CoversClass(WorkflowRuns::class)]
#[CoversClass(WorkflowRun::class)]
#[CoversClass(WorkflowMetrics::class)]
#[CoversClass(WorkflowTraceContext::class)]
#[CoversClass(WorkflowTenantId::class)]
#[CoversClass(TenantHeader::class)]
#[CoversClass(TracedWorkerFactory::class)]
#[CoversClass(FlushingConnection::class)]
final class WorkflowTraceInterceptorTest extends TestCase
{
    private const string TRACE_ID = '4bf92f3577b34da6a3ce929d0e0e4736';
    private const string PARENT_ID = '00f067aa0ba902b7';
    private const string TRACEPARENT = '00-' . self::TRACE_ID . '-' . self::PARENT_ID . '-01';
    private const string TENANT = '01MAP3JAMFH5BFRS1CY3KEY89T';
    private const string STARTED = '2026-12-25T10:00:00+00:00';
    private const string ENDED = '2026-12-25T10:00:07+00:00';

    private RecordedSpans $spans;
    private RecordedMetrics $metrics;
    private RecordedLogs $logs;

    protected function setUp(): void
    {
        $this->spans = RecordedSpans::start();
        $this->metrics = RecordedMetrics::start();
        $this->logs = RecordedLogs::start();
    }

    protected function tearDown(): void
    {
        $this->logs->stop();
        $this->metrics->stop();
        $this->spans->stop();
    }

    public function testARunIsOneSpanBetweenTheCommandAndItsActivities(): void
    {
        $tasks = self::work(new WorkflowTasks()->start('traced', self::TRACEPARENT, self::TENANT, self::STARTED)->complete(self::ENDED));

        [$span] = $this->spans->spans() + [null];
        self::assertNotNull($span);
        self::assertCount(1, $this->spans->spans());
        self::assertSame('workflow traced', $span->getName());
        self::assertSame([self::TRACE_ID, self::PARENT_ID, WorkflowRun::spanId(WorkflowTasks::RUN_ID)], [$span->getTraceId(), $span->getParentSpanId(), $span->getSpanId()]);
        self::assertSame([
            'temporal.workflow.type' => 'traced',
            'temporal.workflow.id' => WorkflowTasks::WORKFLOW_ID,
            'temporal.workflow.run_id' => WorkflowTasks::RUN_ID,
            'outcome' => 'completed',
            'tenant_id' => self::TENANT,
        ], $span->getAttributes()->toArray());
        self::assertSame(StatusCode::STATUS_UNSET, $span->getStatus()->getCode());
        [$activity] = $tasks->commands('ExecuteActivity') + [[]];
        self::assertEqualsCanonicalizing([
            TraceHeader::NAME => ['traceparent' => sprintf('00-%s-%s-01', self::TRACE_ID, $span->getSpanId())],
            TenantHeader::NAME => self::TENANT,
        ], WorkflowTasks::header($activity));
        self::assertSame([['value' => 1, 'attributes' => ['temporal.workflow.type' => 'traced', 'outcome' => 'completed']]], $this->metrics->points(WorkflowMetrics::RUNS));
    }

    public function testAProcessThatTakesTheRunUpEndsItsOneSpanWithTheSameIdAndStart(): void
    {
        self::work(new WorkflowTasks()->start('traced', self::TRACEPARENT, self::TENANT, self::STARTED, replay: true)->complete(self::ENDED));

        [$span] = $this->spans->spans() + [null];
        self::assertNotNull($span);
        self::assertCount(1, $this->spans->spans());
        self::assertSame(WorkflowRun::spanId(WorkflowTasks::RUN_ID), $span->getSpanId());
        self::assertSame(new \DateTimeImmutable(self::STARTED)->getTimestamp() * 1_000_000_000, $span->getStartEpochNanos());
        self::assertSame([], $this->logs->records());
    }

    public function testAReplayOfAWholeRunRecordsNothingAndAnswersTheSame(): void
    {
        $live = self::work(new WorkflowTasks()->start('traced', self::TRACEPARENT, self::TENANT, self::STARTED)->complete(self::ENDED));
        $this->spans->clear();
        $runs = $this->metrics->last(WorkflowMetrics::RUNS);

        $replayed = self::work(new WorkflowTasks()->start('traced', self::TRACEPARENT, self::TENANT, self::STARTED, replay: true)->complete(self::ENDED, replay: true));

        self::assertSame([], $this->spans->spans());
        self::assertSame([1, 1], [$runs, $this->metrics->last(WorkflowMetrics::RUNS)]);
        self::assertSame(array_column($live->commands, 'command'), array_column($replayed->commands, 'command'));
        self::assertSame(WorkflowTasks::header($live->commands('ExecuteActivity')[0] ?? []), WorkflowTasks::header($replayed->commands('ExecuteActivity')[0] ?? []));
    }

    #[TestWith([false, 'failed', ApplicationFailure::class])]
    #[TestWith([true, 'cancelled', CanceledFailure::class])]
    public function testAFailedRunNamesTheClassOfTheFailureAndNoneOfItsText(bool $cancelled, string $outcome, string $class): void
    {
        self::work(new WorkflowTasks()->start('traced', self::TRACEPARENT, self::TENANT, self::STARTED)->fail(self::ENDED, $cancelled));

        [$span] = $this->spans->spans() + [null];
        self::assertNotNull($span);
        self::assertSame($outcome, $span->getAttributes()->get('outcome'));
        self::assertSame([StatusCode::STATUS_ERROR, $class], [$span->getStatus()->getCode(), $span->getStatus()->getDescription()]);
        self::assertStringNotContainsString('Jo Example', $this->spans->dump());
        self::assertSame([['value' => 1, 'attributes' => ['temporal.workflow.type' => 'traced', 'outcome' => $outcome]]], $this->metrics->points(WorkflowMetrics::RUNS));
    }

    public function testARunThatContinuesEndsItsSpanAndHandsItOnAsTheParent(): void
    {
        $tasks = self::work(new WorkflowTasks()->start('continued', self::TRACEPARENT, self::TENANT, self::STARTED));

        [$span] = $this->spans->spans() + [null];
        self::assertNotNull($span);
        self::assertSame('continued', $span->getAttributes()->get('outcome'));
        [$next] = $tasks->commands('ContinueAsNew') + [[]];
        self::assertSame(['traceparent' => sprintf('00-%s-%s-01', self::TRACE_ID, $span->getSpanId())], WorkflowTasks::header($next)[TraceHeader::NAME] ?? null);
    }

    public function testARunStartedByHandHasNoSpanButCounts(): void
    {
        $tasks = self::work(new WorkflowTasks()->start('traced', null, null, self::STARTED)->complete(self::ENDED));

        self::assertSame([], $this->spans->spans());
        self::assertSame([], WorkflowTasks::header($tasks->commands('ExecuteActivity')[0] ?? []));
        self::assertSame(1, $this->metrics->last(WorkflowMetrics::RUNS));
        self::assertSame([], self::field($this->logs, 'tenant_id'));
    }

    public function testTheLinesOfAWorkflowCarryItsTraceItsSpanAndItsTenant(): void
    {
        self::work(new WorkflowTasks()->start('traced', self::TRACEPARENT, self::TENANT, self::STARTED)->complete(self::ENDED));

        [$line] = $this->logs->records() + [null];
        self::assertNotNull($line);
        self::assertSame(TracedWorkflow::LINE, $line->getBody());
        self::assertSame([self::TRACE_ID, WorkflowRun::spanId(WorkflowTasks::RUN_ID)], [$line->getSpanContext()?->getTraceId(), $line->getSpanContext()?->getSpanId()]);
        self::assertSame([self::TENANT], self::field($this->logs, 'tenant_id'));
    }

    public function testEachTaskEndsWithTheExportOfItsTelemetryAndWithoutACurrentRun(): void
    {
        $runs = new WorkflowRuns();
        $between = [];
        $tasks = new WorkflowTasks()->start('traced', self::TRACEPARENT, self::TENANT, self::STARTED)->complete(self::ENDED);
        $tasks->between = function () use ($runs, &$between): void {
            $between[] = [
                count($this->logs->records()),
                count($this->spans->spans()),
                new WorkflowTraceContext(new CurrentSpanTraceContext(), $runs)->traceParent(),
                new WorkflowTenantId(new NoTenant(), $runs)->tenantId(),
            ];
        };

        self::work($tasks, $runs);

        self::assertSame([[1, 0, null, null], [1, 1, null, null]], $between);
    }

    public function testATaskThatEndsWithAnErrorExportsAndLeavesNoRunCurrentEither(): void
    {
        $runs = new WorkflowRuns();
        $between = [];
        $tasks = new WorkflowTasks()->start('traced', self::TRACEPARENT, self::TENANT, self::STARTED)->completeAndBreak(self::ENDED);
        $tasks->between = function () use ($runs, &$between): void {
            $between[] = [count($this->spans->spans()), Facade::getCurrentContext(), $runs->current()];
            // Waits for the export of the next task.
            Globals::tracerProvider()->getTracer('test')->spanBuilder('recorded')->startSpan()->end();
        };

        self::work($tasks, $runs);

        self::assertCount(1, $tasks->errors);
        self::assertSame([[0, null, null], [1, null, null]], $between);
    }

    public function testADestroyedWorkflowThatTheSdkLeavesCurrentIsNoRun(): void
    {
        $runs = new WorkflowRuns();
        $left = [];
        $tasks = new WorkflowTasks()->start('traced', self::TRACEPARENT, self::TENANT, self::STARTED)->complete(self::ENDED, destroy: true);
        $tasks->answered = static function () use ($runs, &$left): void {
            $left[] = [Facade::getCurrentContext() !== null, $runs->current()?->tenantId];
        };

        self::work($tasks, $runs);

        self::assertSame([[false, null], [true, null]], $left);
    }

    /**
     * @return list<mixed>
     */
    private static function field(RecordedLogs $logs, string $name): array
    {
        return array_values(array_filter(array_map(static fn($record): mixed => $record->getAttributes()->get($name), $logs->records()), is_string(...)));
    }

    /**
     * Runs the tasks in a worker with the interceptor and the worker factory of the bundle, which exports after each.
     */
    private static function work(WorkflowTasks $tasks, WorkflowRuns $runs = new WorkflowRuns()): WorkflowTasks
    {
        $rpc = new class implements RPCConnectionInterface {
            public function call(string $method, mixed $payload): null
            {
                return null;
            }
        };
        $correlation = new CorrelationProcessor(
            new WorkflowTraceContext(new CurrentSpanTraceContext(), $runs),
            new SecurityTokenPrincipalId(),
            new WorkflowTenantId(new NoTenant(), $runs),
        );
        $factory = TracedWorkerFactory::create(rpc: $rpc);
        $factory->newWorker(
            WorkflowTasks::TASK_QUEUE,
            interceptorProvider: new SimplePipelineProvider([new WorkflowTraceInterceptor($runs, new WorkflowMetrics(Globals::meterProvider()))]),
            logger: new Logger('temporal', [new OtlpHandler('info')], [$correlation]),
        )
            ->registerWorkflowTypes(TracedWorkflow::class, ContinuedWorkflow::class)
            ->registerActivity(TracedActivity::class);
        $factory->run($tasks);

        return $tasks;
    }
}
