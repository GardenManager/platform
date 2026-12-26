<?php

declare(strict_types=1);

namespace GardenManager\Platform\Temporal\Workflow;

use Closure;
use GardenManager\Platform\Temporal\Activity\StepFailed;
use Generator;
use Temporal\Activity\ActivityOptions;
use Temporal\Common\RetryOptions;
use Temporal\Exception\Failure\ActivityFailure;
use Temporal\Exception\Failure\ApplicationFailure;
use Temporal\Workflow;

/**
 * How the steps of a workflow are retried, as the consumers of events retry: a transient failure for as long as it takes,
 * 1 s to 60 s apart, and any other until it failed ATTEMPTS times. A compensation, and a step that nothing undoes, is
 * retried until it succeeds, whatever its failure.
 */
final class Steps
{
    public const int ATTEMPTS = 5;

    /**
     * For the activities that attempt() calls.
     *
     * @param int $timeout the seconds of one attempt
     */
    public static function options(int $timeout = 30): ActivityOptions
    {
        return self::retried($timeout, RetryOptions::new()->withNonRetryableExceptions([StepFailed::class]));
    }

    /**
     * For the activities that undo a step.
     *
     * @param int $timeout the seconds of one attempt
     */
    public static function compensationOptions(int $timeout = 30): ActivityOptions
    {
        return self::persistentOptions($timeout);
    }

    /**
     * For the activities of a workflow that nothing undoes, or not any more: each is retried until it succeeds, whatever
     * its failure, without attempt().
     *
     * @param int $timeout the seconds of one attempt
     */
    public static function persistentOptions(int $timeout = 30): ActivityOptions
    {
        return self::retried($timeout, RetryOptions::new());
    }

    /**
     * Runs a step until it succeeds or failed ATTEMPTS times other than transiently, waiting 1, 2, 4 and 8 s in between.
     *
     * @param Closure(): mixed $step the call of an activity through a stub with options()
     *
     * @return Generator<mixed, mixed, mixed, mixed>
     *
     * @throws ActivityFailure
     */
    public static function attempt(Closure $step): Generator
    {
        for ($failures = 1; ; ++$failures) {
            try {
                return yield $step();
            } catch (ActivityFailure $failure) {
                $cause = $failure->getPrevious();
                if ($failures >= self::ATTEMPTS || !$cause instanceof ApplicationFailure || StepFailed::class !== $cause->getType()) {
                    throw $failure;
                }
            }
            yield Workflow::timer(2 ** ($failures - 1));
        }
    }

    private static function retried(int $timeout, RetryOptions $retry): ActivityOptions
    {
        return ActivityOptions::new()
            ->withStartToCloseTimeout($timeout)
            ->withRetryOptions($retry->withInitialInterval(1)->withBackoffCoefficient(2)->withMaximumInterval(60));
    }
}
