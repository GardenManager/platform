<?php

declare(strict_types=1);

namespace GardenManager\Platform\Temporal\Tests\Unit\Workflow;

use DateInterval;
use GardenManager\Platform\Temporal\Activity\StepFailed;
use GardenManager\Platform\Temporal\Activity\StepUnavailable;
use GardenManager\Platform\Temporal\Workflow\Steps;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Temporal\Activity\ActivityOptions;
use Temporal\DataConverter\EncodedValues;
use Temporal\Exception\Failure\ActivityFailure;
use Temporal\Exception\Failure\ApplicationFailure;
use Temporal\Exception\Failure\CanceledFailure;
use Throwable;

/**
 * What Temporal retries by itself and what the workflow does not try again; make test-tenant-provisioning counts the
 * attempts of a step.
 */
#[CoversClass(Steps::class)]
final class StepsTest extends TestCase
{
    public function testTemporalLeavesAFailedStepToTheWorkflowAndRetriesAnyOtherWithoutALimit(): void
    {
        self::assertSame([StepFailed::class], self::policy(Steps::options()));
    }

    public function testTemporalRetriesACompensationWhateverItsFailure(): void
    {
        self::assertSame([], self::policy(Steps::compensationOptions()));
    }

    public function testAStepAnswersWhatItsActivityAnswers(): void
    {
        $attempt = Steps::attempt(static fn(): string => 'the call of the activity');

        self::assertSame('the call of the activity', $attempt->current());
        $attempt->send('the answer');

        self::assertFalse($attempt->valid());
        self::assertSame('the answer', $attempt->getReturn());
    }

    /**
     * @return iterable<string, array{Throwable}>
     */
    public static function causes(): iterable
    {
        yield 'a cancelled run' => [new CanceledFailure('cancelled', EncodedValues::empty())];
        yield 'a failure of another type' => [new ApplicationFailure('away', StepUnavailable::class, false)];
    }

    #[DataProvider('causes')]
    public function testAStepThatDidNotFailItselfIsNotTriedAgain(Throwable $cause): void
    {
        $failure = new ActivityFailure(1, 2, 'step', '1', 0, 'worker', $cause);
        $attempt = Steps::attempt(static fn(): null => null);
        $attempt->current();

        $this->expectExceptionObject($failure);

        $attempt->throw($failure);
    }

    /**
     * @return array<class-string> the exceptions that Temporal does not retry
     */
    private static function policy(ActivityOptions $options): array
    {
        $retry = $options->retryOptions;
        self::assertNotNull($retry);
        self::assertSame(0, $retry->maximumAttempts);
        self::assertNotNull($retry->initialInterval);
        self::assertNotNull($retry->maximumInterval);
        self::assertSame([1, 60, 30], array_map(static fn(DateInterval $interval): int => 60 * $interval->i + $interval->s, [$retry->initialInterval, $retry->maximumInterval, $options->startToCloseTimeout]));

        return $retry->nonRetryableExceptions;
    }
}
