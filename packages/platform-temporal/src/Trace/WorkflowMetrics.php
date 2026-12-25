<?php

declare(strict_types=1);

namespace GardenManager\Platform\Temporal\Trace;

use GardenManager\Platform\Temporal\Activity\StepUnavailable;
use OpenTelemetry\API\Metrics\CounterInterface;
use OpenTelemetry\API\Metrics\MeterProviderInterface;
use Temporal\Exception\Client\ActivityCompletionException;
use Temporal\Exception\Failure\CanceledFailure;
use Throwable;

/**
 * The counters of a worker: the runs that ended and the attempts of the activities, each by its outcome.
 */
final readonly class WorkflowMetrics
{
    public const string RUNS = 'workflow.runs';
    public const string ATTEMPTS = 'workflow.activity.attempts';

    public const string COMPLETED = 'completed';
    public const string FAILED = 'failed';
    public const string CANCELLED = 'cancelled';
    public const string CONTINUED = 'continued';
    /** The activity could not reach what it needs, and Temporal tries it again for as long as it takes. */
    public const string UNAVAILABLE = 'unavailable';

    private CounterInterface $runs;
    private CounterInterface $attempts;

    public function __construct(MeterProviderInterface $meters)
    {
        $meter = $meters->getMeter('garden-manager/workflow');
        $this->runs = $meter->createCounter(self::RUNS, '{run}', 'Runs of workflows that ended, by outcome');
        $this->attempts = $meter->createCounter(self::ATTEMPTS, '{attempt}', 'Attempts of activities, by outcome');
    }

    public function run(string $workflowType, string $outcome): void
    {
        $this->runs->add(1, [SpanAttribute::WORKFLOW_TYPE => $workflowType, SpanAttribute::OUTCOME => $outcome]);
    }

    public function attempt(string $workflowType, string $activityType, ?Throwable $failure): void
    {
        $this->attempts->add(1, [
            SpanAttribute::WORKFLOW_TYPE => $workflowType,
            SpanAttribute::ACTIVITY_TYPE => $activityType,
            SpanAttribute::OUTCOME => match (true) {
                null === $failure => self::COMPLETED,
                $failure instanceof ActivityCompletionException => self::CANCELLED,
                $failure instanceof StepUnavailable => self::UNAVAILABLE,
                default => self::FAILED,
            },
        ]);
    }

    /**
     * The outcome of a run that ended with $failure. A cancelled run fails with the activity it was waiting for.
     */
    public static function outcome(?Throwable $failure): string
    {
        for ($cause = $failure; null !== $cause; $cause = $cause->getPrevious()) {
            if ($cause instanceof CanceledFailure) {
                return self::CANCELLED;
            }
        }

        return null === $failure ? self::COMPLETED : self::FAILED;
    }
}
