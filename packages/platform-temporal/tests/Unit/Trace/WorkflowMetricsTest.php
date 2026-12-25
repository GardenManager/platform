<?php

declare(strict_types=1);

namespace GardenManager\Platform\Temporal\Tests\Unit\Trace;

use GardenManager\Platform\Observability\OpenTelemetry\Telemetry;
use GardenManager\Platform\Observability\Testing\RecordedMetrics;
use GardenManager\Platform\Temporal\Activity\StepFailed;
use GardenManager\Platform\Temporal\Activity\StepUnavailable;
use GardenManager\Platform\Temporal\Trace\WorkflowMetrics;
use OpenTelemetry\API\Globals;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Temporal\Exception\Client\ActivityCanceledException;
use Throwable;

#[CoversClass(WorkflowMetrics::class)]
final class WorkflowMetricsTest extends TestCase
{
    /**
     * @return iterable<string, array{Throwable|null, string}>
     */
    public static function attempts(): iterable
    {
        yield 'an attempt that returned' => [null, 'completed'];
        yield 'a step that could not reach what it needs' => [new StepUnavailable('traced.work', RuntimeException::class), 'unavailable'];
        yield 'a step that failed' => [new StepFailed('traced.work', RuntimeException::class), 'failed'];
        yield 'an attempt that its heartbeat ended' => [new ActivityCanceledException(), 'cancelled'];
    }

    #[DataProvider('attempts')]
    public function testAnAttemptCountsByItsOutcome(?Throwable $failure, string $outcome): void
    {
        $metrics = RecordedMetrics::start();
        try {
            new WorkflowMetrics(Globals::meterProvider())->attempt('traced', 'traced.work', $failure);
            Telemetry::flush();

            self::assertSame(
                [['value' => 1, 'attributes' => ['temporal.workflow.type' => 'traced', 'temporal.activity.type' => 'traced.work', 'outcome' => $outcome]]],
                $metrics->points(WorkflowMetrics::ATTEMPTS),
            );
        } finally {
            $metrics->stop();
        }
    }
}
