<?php

declare(strict_types=1);

namespace GardenManager\Platform\Temporal\Starter;

use DateTimeImmutable;
use Doctrine\DBAL\Exception as DbalException;
use GardenManager\Platform\Messaging\Outage\Outage;
use GardenManager\Platform\Messaging\Relay\Backlog;
use GardenManager\Platform\Messaging\Relay\LeaderLock;
use GardenManager\Platform\Observability\OpenTelemetry\Telemetry;
use GardenManager\Platform\Temporal\Metrics\ReportedMetrics;
use GardenManager\Platform\Temporal\Trace\SpanAttribute;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Contracts\Service\ResetInterface;
use Throwable;

/**
 * Starts the workflows that the commands of a service asked for while it holds its leader lock; a follower waits for the
 * lock. A start is removed only after Temporal confirmed it, so one that comes again finds its id taken, which counts as
 * started.
 *
 * There is no order between two starts. One that Temporal refuses waits alone, twice as long after each refusal, and is
 * tried for as long as it takes; so does one that gets no answer while others do. When Temporal does not answer, every
 * start waits, and the starter tries another one every retry delay. It logs the loss of Temporal and of the database once each, a reminder once a minute and the return once.
 *
 * Each attempt is a span in the trace of the command.
 */
final class WorkflowStarter implements ResetInterface
{
    private const int SLEEP_STEP = 100;
    private const string NO_ANSWER = 'NO_ANSWER';

    private bool $stopping = false;
    private bool $leading = false;
    private ?int $reportedAt = null;
    private ?Backlog $backlog = null;
    /** @var array<int, int> the last attempt without an answer of each start, by position */
    private array $unanswered = [];
    private int $attempts = 0;
    private readonly Outage $database;
    private readonly Outage $temporal;

    /**
     * @param iterable<ReportedMetrics> $reported
     */
    public function __construct(
        private readonly LeaderLock $lock,
        private readonly StartRepository $starts,
        private readonly WorkflowService $workflows,
        private readonly StarterMetrics $metrics,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
        private readonly StarterOptions $options = new StarterOptions(),
        private readonly iterable $reported = [],
    ) {
        $this->database = new Outage($clock);
        $this->temporal = new Outage($clock);
    }

    /**
     * Starts workflows until stop() is called; a signal handler calls it.
     */
    public function run(): void
    {
        try {
            while (!$this->stopping) {
                try {
                    $this->follow();
                } catch (DbalException $exception) {
                    $this->lost($this->database, 'its database', $exception);
                    $this->resign();
                    $this->report();
                    $this->pause($this->options->retryDelay);
                }
            }
        } finally {
            $this->lock->release();
            if ($this->leading) {
                $this->logger->info('The workflow starter stopped and released the leader lock.');
            }
            $this->leading = false;
            $this->report(true);
        }
    }

    public function stop(): void
    {
        $this->stopping = true;
    }

    public function reset(): void
    {
        $this->stopping = false;
        $this->leading = false;
        $this->reportedAt = null;
        $this->backlog = null;
        $this->unanswered = [];
        $this->attempts = 0;
        $this->database->reset();
        $this->temporal->reset();
    }

    private function follow(): void
    {
        $acquired = $this->lock->acquire();
        if ($this->database->ongoing()) {
            $this->backlog = $this->starts->backlog();
            $this->starts->due($this->clock->now(), 1);
            $this->returned($this->database, 'its database');
        }
        if (!$acquired) {
            $this->report();
            $this->pause($this->options->lockInterval);

            return;
        }
        $this->leading = true;
        $this->logger->info('The workflow starter took the leader lock.');
        $this->report(true);
        while (!$this->stopping && $this->leading) {
            $due = $this->starts->due($this->clock->now(), $this->options->batchSize);
            $answered = $this->startAll($due);
            $this->report();
            if (!$answered) {
                $this->pause($this->options->retryDelay);
            } elseif ([] === $due) {
                $this->pause($this->options->pollInterval);
            }
        }
    }

    /**
     * Starts one after the other, those that got no answer before last, and returns false once Temporal does not answer.
     *
     * @param list<PendingStart> $due
     */
    private function startAll(array $due): bool
    {
        usort($due, fn(PendingStart $a, PendingStart $b): int => ($this->unanswered[$a->position] ?? 0) <=> ($this->unanswered[$b->position] ?? 0));
        $answered = false;
        foreach ($due as $start) {
            if ($this->stopping || !$this->leading) {
                break;
            }
            try {
                $new = $this->attempt($start);
            } catch (ServiceUnavailable $exception) {
                if ($answered) {
                    $this->postpone($start, self::NO_ANSWER, $exception);
                } else {
                    $this->unanswered[$start->position] = ++$this->attempts;
                    $this->lost($this->temporal, 'Temporal', $exception);
                }

                return false;
            } catch (StartRefused $exception) {
                $answered = true;
                $this->returned($this->temporal, 'Temporal');
                $this->postpone($start, $exception->reason, $exception);

                continue;
            }
            $answered = true;
            $this->returned($this->temporal, 'Temporal');
            $this->starts->confirm($start);
            unset($this->unanswered[$start->position]);
            $this->logger->info($new ? 'The workflow {workflow_id} started.' : 'The workflow {workflow_id} was started before.', self::context($start));
            $this->report();
        }

        return true;
    }

    /**
     * @throws ServiceUnavailable
     * @throws StartRefused
     */
    private function attempt(PendingStart $start): bool
    {
        $span = Globals::tracerProvider()->getTracer('garden-manager/workflow-starter')
            ->spanBuilder('start ' . $start->workflowType)
            ->setSpanKind(SpanKind::KIND_PRODUCER)
            ->setParent(TraceContextPropagator::getInstance()->extract(['traceparent' => $start->traceparent]))
            ->setAttribute(SpanAttribute::WORKFLOW_TYPE, $start->workflowType)
            ->setAttribute(SpanAttribute::WORKFLOW_ID, $start->workflowId)
            ->setAttribute(SpanAttribute::TENANT_ID, $start->tenantId)
            ->startSpan();
        try {
            return $this->workflows->start($start);
        } catch (Throwable $exception) {
            $span->recordException($exception);
            $span->setStatus(StatusCode::STATUS_ERROR, $exception::class);

            throw $exception;
        } finally {
            $span->end();
        }
    }

    private function postpone(PendingStart $start, string $reason, Throwable $exception): void
    {
        unset($this->unanswered[$start->position]);
        $refusals = $start->refusals + 1;
        $wait = $this->options->backoffAfter($refusals);
        $this->starts->postpone($start, $this->clock->now()->modify(sprintf('+%d milliseconds', $wait)), $reason);
        $this->logger->error('Temporal did not start the workflow {workflow_id}: {reason}. The next attempt is in {seconds} s.', self::context($start) + [
            'reason' => $reason,
            'refusals' => $refusals,
            'seconds' => $wait / 1000,
            'exception' => $exception,
        ]);
    }

    /**
     * Checks the lock and exports the metrics, once per metrics interval unless forced. During an outage of the database
     * it leaves it alone and exports the backlog it read last.
     */
    private function report(bool $force = false): void
    {
        $now = $this->clock->now();
        $milliseconds = self::milliseconds($now);
        if (!$force && null !== $this->reportedAt && $milliseconds < $this->reportedAt + $this->options->metricsInterval) {
            return;
        }
        $this->reportedAt = $milliseconds;
        if (!$this->database->ongoing()) {
            try {
                if ($this->leading && !$this->lock->held()) {
                    $this->logger->warning('The workflow starter lost the leader lock.');
                    $this->leading = false;
                }
                $this->backlog = $this->starts->backlog();
                foreach ($this->reported as $metrics) {
                    $metrics->record($now);
                }
            } catch (DbalException $exception) {
                $this->lost($this->database, 'its database', $exception);
                $this->resign();
            }
        }
        $this->metrics->record($this->backlog, $this->leading, $now);
        Telemetry::flush();
    }

    private function lost(Outage $outage, string $service, Throwable $exception): void
    {
        if ($outage->failed()) {
            $this->logger->error('The workflow starter lost its connection to {service}.', ['service' => $service, 'exception' => $exception]);
        } elseif (null !== $seconds = $outage->reminder()) {
            $this->logger->warning('The workflow starter has been without its connection to {service} for {seconds} s.', ['service' => $service, 'seconds' => $seconds, 'exception' => $exception]);
        }
    }

    private function returned(Outage $outage, string $service): void
    {
        if (null !== $seconds = $outage->ended()) {
            $this->logger->info('The workflow starter reached {service} again after {seconds} s.', ['service' => $service, 'seconds' => $seconds]);
        }
    }

    private function resign(): void
    {
        $this->leading = false;
        $this->lock->lose();
    }

    private function pause(int $milliseconds): void
    {
        $until = self::milliseconds($this->clock->now()) + $milliseconds;
        while (!$this->stopping && self::milliseconds($this->clock->now()) < $until) {
            $this->clock->sleep(min(self::SLEEP_STEP, $milliseconds) / 1000);
        }
    }

    /**
     * @return array<string, string>
     */
    private static function context(PendingStart $start): array
    {
        return ['start_id' => $start->id, 'workflow_type' => $start->workflowType, 'workflow_id' => $start->workflowId];
    }

    private static function milliseconds(DateTimeImmutable $time): int
    {
        return $time->getTimestamp() * 1000 + (int) $time->format('v');
    }
}
