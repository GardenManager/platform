<?php

declare(strict_types=1);

namespace GardenManager\Platform\Temporal\Tests\Integration\Activity;

use Doctrine\DBAL\Connection;
use GardenManager\Platform\Temporal\Activity\ActivityInProgress;
use GardenManager\Platform\Temporal\Activity\ExecutionRecords;
use GardenManager\Platform\Temporal\Tests\Fixture\ExecutionTable;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Uid\Ulid;
use Temporal\Activity\ActivityInfo;
use Temporal\DataConverter\DataConverter;
use Temporal\Workflow\WorkflowExecution;

/**
 * Two attempts of one activity at the same time, each on a session of its own.
 */
#[CoversClass(ExecutionRecords::class)]
#[CoversClass(ActivityInProgress::class)]
final class ExecutionRecordsTest extends TestCase
{
    private Connection $first;
    private Connection $second;
    private Ulid $tenant;

    protected function setUp(): void
    {
        ExecutionTable::create();
        [$this->first, $this->second] = [ExecutionTable::session(), ExecutionTable::session()];
        $this->tenant = new Ulid();
    }

    protected function tearDown(): void
    {
        $this->first->close();
        $this->second->close();
        ExecutionTable::drop();
    }

    public function testAnAttemptThatFindsAnotherAtWorkFailsTransientlyAndGetsItsResultOnceItCommitted(): void
    {
        $this->first->beginTransaction();
        self::assertTrue($this->answerOf($this->first, true));

        self::assertInstanceOf(ActivityInProgress::class, $this->failureOf($this->second));

        $this->first->commit();
        self::assertTrue($this->second->transactional(fn(): bool => $this->answerOf($this->second, false)), 'The recorded result, not that of the second attempt.');
    }

    public function testAnAttemptDoesTheWorkThatAnotherRolledBack(): void
    {
        $this->first->beginTransaction();
        $this->answerOf($this->first, true);
        $this->first->rollBack();

        self::assertFalse($this->second->transactional(fn(): bool => $this->answerOf($this->second, false)));
    }

    public function testAnActivityWithoutAResultIsRecordedToo(): void
    {
        $activity = self::activity('run-1', '5');
        $answer = fn(?bool $result): ?bool => $this->first->transactional(fn(): ?bool => $this->records($this->first)->once($this->tenant, $activity, static fn(): ?bool => $result));

        self::assertSame([null, null], [$answer(null), $answer(true)], 'The recorded result, not that of the second attempt.');
    }

    public function testOtherActivitiesDoNotWait(): void
    {
        $this->first->beginTransaction();
        $this->answerOf($this->first, true);

        self::assertFalse($this->second->transactional(fn(): bool => $this->answerOf($this->second, false, activity: '6')));
        self::assertFalse($this->second->transactional(fn(): bool => $this->answerOf($this->second, false, run: 'run-2')));
        $this->first->rollBack();
    }

    public function testTheWorkKeepsTheLockTimeoutOfItsSession(): void
    {
        $this->first->executeStatement("SET lock_timeout = '7s'");

        $timeout = $this->first->transactional(function (): mixed {
            $this->answerOf($this->first, true);

            return $this->first->fetchOne('SHOW lock_timeout');
        });

        self::assertSame('7s', $timeout);
    }

    public function testAnActivityWithoutATransactionOrAWorkflowDoesNoWork(): void
    {
        $refusals = [];
        foreach (['run-1', null] as $run) {
            try {
                $refusals[] = $this->records($this->first)->once($this->tenant, self::activity($run, '5'), static fn(): string => 'The work ran.');
            } catch (LogicException $refused) {
                $refusals[] = $refused->getMessage();
            }
        }

        self::assertSame(['An activity is recorded in the transaction of its work, and none is open.', 'An activity that belongs to no run of a workflow has no key.'], $refusals);
    }

    private function failureOf(Connection $session): ?ActivityInProgress
    {
        try {
            $session->transactional(fn(): bool => $this->answerOf($session, false));
        } catch (ActivityInProgress $inProgress) {
            return $inProgress;
        }

        return null;
    }

    /**
     * @param non-empty-string $run
     */
    private function answerOf(Connection $session, bool $result, string $run = 'run-1', string $activity = '5'): bool
    {
        return $this->records($session)->once($this->tenant, self::activity($run, $activity), static fn(): bool => $result);
    }

    private function records(Connection $session): ExecutionRecords
    {
        return new ExecutionRecords($session, DataConverter::createDefault(), new NativeClock(), new NullLogger(), 100);
    }

    /**
     * @param non-empty-string|null $run
     */
    private static function activity(?string $run, string $id): ActivityInfo
    {
        $activity = new ActivityInfo();
        $activity->id = $id;
        $activity->workflowExecution = null === $run ? null : new WorkflowExecution('test/1', $run);

        return $activity;
    }
}
