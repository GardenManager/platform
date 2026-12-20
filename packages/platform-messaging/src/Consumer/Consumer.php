<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Consumer;

use DateInterval;
use DateTimeImmutable;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\DBAL\Exception\ConnectionException;
use Doctrine\DBAL\Exception\RetryableException;
use GardenManager\PHPStan\WorkerState;
use GardenManager\Platform\Messaging\Outage\DatabaseOutage;
use GardenManager\Platform\Observability\OpenTelemetry\Telemetry;
use LogicException;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Throwable;

/**
 * Consumes the records of its group one at a time, in the order of each partition, and commits the offset after a
 * record only once it is processed: handled in the tenant transaction that also records it in the inbox, a duplicate
 * the inbox already holds or its handler finds processed before, of a type without a handler, or dead-lettered.
 *
 * A failed attempt is retried in place, so that no later record of its partition overtakes it. Meanwhile the consumer
 * pauses its partitions and keeps polling, which keeps it in the group however long the retries take. A transient
 * failure, of the database or one a handler marks with TransientFailure, is retried for as long as it takes; any other
 * failure is retried until the handler failed on as many attempts as allowed, and then the record is dead-lettered,
 * as is a record that is no valid event, or one its handler refuses with UnprocessableEvent. A record whose
 * partition went to another member during a retry is given up uncommitted; the other member processes it again.
 * Each failed attempt logs a warning, but one that could not reach the database: the consumer logs the loss of its
 * database once, a reminder with the latest cause once a minute and its return once, at the next attempt that reached
 * it. A record given up ends the outage without a line.
 *
 * Each record is processed in a consumer span, a child of the traceparent of its event. The span holds the exceptions
 * of the first failed attempts of its record as events, each with its attempt, then only that of the last one, which
 * it records when it ends, and the number of failed attempts.
 */
#[WorkerState(reason: 'The loop lives as long as the consumer process: its stop request, the records that arrived during a retry, the times of its housekeeping and an outage of its database. The services of each message are reset around it.')]
final class Consumer
{
    /**
     * How many failed attempts of a record have their exception on its span; of the later ones only the last has.
     */
    public const int RECORDED_FAILURES = 10;
    public const string ATTEMPT = 'consumer.attempt';
    public const string FAILED_ATTEMPTS = 'consumer.failed_attempts';

    private bool $stopping = false;
    /** @var list<Record> */
    private array $later = [];
    private ?int $reportedAt = null;
    private ?int $pruneAt = null;
    private readonly DatabaseOutage $outage;

    public function __construct(
        private readonly EventSource $source,
        private readonly EventDecoder $decoder,
        private readonly EventHandlers $handlers,
        private readonly EventProcessor $processor,
        private readonly DeadLetters $deadLetters,
        private readonly InboxRetentionRepository $inbox,
        private readonly ConsumerMetrics $metrics,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
        private readonly ConsumerOptions $options = new ConsumerOptions(),
    ) {
        $this->outage = new DatabaseOutage($clock);
    }

    /**
     * Consumes until stop() is called; a signal handler calls it. The record in process is finished and committed
     * first, unless it waits for another attempt.
     */
    public function run(): void
    {
        $this->source->open();
        $this->logger->info('The event consumer joined the group {group}.', ['group' => $this->options->group]);
        try {
            while (!$this->stopping) {
                $this->report();
                $this->prune();
                $this->deadLetters->poll();
                $record = array_shift($this->later) ?? $this->source->receive($this->options->pollTimeout);
                if (null !== $record && $this->source->owns($record)) {
                    $this->consume($record);
                }
            }
        } finally {
            $this->later = [];
            $this->source->close();
            $this->report(true);
            $this->logger->info('The event consumer stopped and left the group {group}.', ['group' => $this->options->group]);
        }
    }

    public function stop(): void
    {
        $this->stopping = true;
    }

    private function consume(Record $record): void
    {
        try {
            $event = $this->decoder->decode($record);
        } catch (InvalidRecord $invalid) {
            $this->trace($record, $record->header('traceparent'), null, function (SpanInterface $span) use ($record, $invalid): void {
                $span->recordException($invalid);
                $this->deadLetter($record, $invalid->reason, $invalid->check, $invalid->getMessage(), 0, $span);
            });

            return;
        }
        if (is_string($event)) {
            $this->logger->info('The event consumer has no handler for {type} and skips the record at {position}.', ['type' => $event, 'position' => $record->position()]);
            $this->commit($record);
            $this->metrics->processed($record, ConsumerMetrics::IGNORED);

            return;
        }
        $this->trace($record, $event->traceparent, $event, function (SpanInterface $span) use ($record, $event): void {
            $this->handle($record, $event, $span);
        });
    }

    private function handle(Record $record, ConsumedEvent $event, SpanInterface $span): void
    {
        $handler = $this->handlers->for($event->type) ?? throw new LogicException(sprintf('No handler takes %s.', $event->type));
        $context = ['type' => $event->type, 'event_id' => $event->id->toBase32(), 'position' => $record->position()];
        $attempt = 0;
        $failed = 0;
        $failures = 0;
        $delay = $this->options->backoff;
        $unrecorded = null;
        try {
            while (true) {
                ++$attempt;
                try {
                    $outcome = $this->processor->process($event, $handler);
                } catch (UnprocessableEvent $exception) {
                    $failed = $attempt;
                    $unrecorded = self::failed($span, $exception, $attempt);
                    $this->reconnected($context);
                    $this->deadLetter($record, DeadLetterReason::Unprocessable, $exception::class, $exception->getMessage(), $attempt, $span);

                    return;
                } catch (Throwable $exception) {
                    $failed = $attempt;
                    $unrecorded = self::failed($span, $exception, $attempt);
                    $unreachable = self::unreachable($exception);
                    if (!$unreachable) {
                        $this->reconnected($context);
                    }
                    $transient = self::transient($exception);
                    if (!$transient && ++$failures >= $this->options->attempts) {
                        $this->logger->error('The handler of {type} failed on {attempt} attempts of the event {event_id}.', [...$context, 'attempt' => $attempt, 'exception' => $exception]);
                        $this->deadLetter($record, DeadLetterReason::RetriesExhausted, $exception::class, $exception->getMessage(), $attempt, $span);

                        return;
                    }
                    if ($unreachable) {
                        $this->lost($exception, $context);
                    } else {
                        $this->logger->warning('The handler of {type} failed on attempt {attempt} of the event {event_id}; it runs again in {delay} ms.', [...$context, 'attempt' => $attempt, 'delay' => $delay, 'transient' => $transient, 'exception' => $exception]);
                    }
                    $this->metrics->retried($record);
                    if (!$this->hold($record, $delay)) {
                        $this->outage->reset();
                        $this->logger->info('The event consumer gave the event {event_id} up before it was processed; it is delivered again.', $context);
                        $span->setStatus(StatusCode::STATUS_ERROR, 'given up');

                        return;
                    }
                    $delay = min($delay * 2, $this->options->maxBackoff);

                    continue;
                }
                $this->reconnected($context);
                $this->commit($record);
                $this->metrics->processed($record, ProcessOutcome::Handled === $outcome ? ConsumerMetrics::HANDLED : ConsumerMetrics::DUPLICATE);
                match ($outcome) {
                    ProcessOutcome::Handled => $this->logger->debug('The event consumer processed the event {event_id}.', $context),
                    ProcessOutcome::HeldByInbox => $this->logger->info('The inbox already holds the event {event_id}; its handler did not run again.', $context),
                    ProcessOutcome::AlreadyProcessed => $this->logger->info('The handler of {type} found the event {event_id} processed before; the inbox holds it again.', $context),
                };

                return;
            }
        } finally {
            if (null !== $unrecorded) {
                $span->recordException($unrecorded['exception'], [self::ATTEMPT => $unrecorded['attempt']]);
            }
            if ($failed > 0) {
                $span->setAttribute(self::FAILED_ATTEMPTS, $failed);
            }
        }
    }

    /**
     * Records the exception of a failed attempt on the span of its record; after the first attempts, returns it with
     * its attempt instead, for the end of the span.
     *
     * @return array{exception: Throwable, attempt: int}|null
     */
    private static function failed(SpanInterface $span, Throwable $exception, int $attempt): ?array
    {
        if ($attempt <= self::RECORDED_FAILURES) {
            $span->recordException($exception, [self::ATTEMPT => $attempt]);

            return null;
        }

        return ['exception' => $exception, 'attempt' => $attempt];
    }

    /**
     * Sends the record to the dead-letter topic of its topic until the broker confirms it, then commits it.
     */
    private function deadLetter(Record $record, DeadLetterReason $reason, string $error, string $message, int $attempts, SpanInterface $span): void
    {
        $letter = new DeadLetter($reason, $error, $message, $attempts, $this->options->group, $this->clock->now());
        $delay = $this->options->backoff;
        while (true) {
            try {
                $this->deadLetters->send($record, $letter);

                break;
            } catch (DeadLetterFailed $exception) {
                $this->logger->error('The dead letter of the record at {position} failed; it is sent again in {delay} ms.', ['position' => $record->position(), 'delay' => $delay, 'exception' => $exception]);
                if (!$this->hold($record, $delay)) {
                    return;
                }
                $delay = min($delay * 2, $this->options->maxBackoff);
            }
        }
        $this->commit($record);
        $this->metrics->deadLettered($record, $reason);
        $span->setStatus(StatusCode::STATUS_ERROR, 'dead-lettered: ' . $reason->value);
        $this->logger->warning('The record at {position} went to the dead-letter topic: {reason}.', ['position' => $record->position(), 'reason' => $reason->value, 'error' => $error, 'attempts' => $attempts]);
    }

    /**
     * Waits before the next attempt with every partition paused, polling all the while; false when the consumer stops
     * or the partition of the record went to another member meanwhile.
     */
    private function hold(Record $record, int $milliseconds): bool
    {
        $this->source->pause();
        try {
            $until = $this->now() + $milliseconds;
            while (!$this->stopping && $this->source->owns($record)) {
                $left = $until - $this->now();
                if ($left <= 0) {
                    return true;
                }
                $other = $this->source->receive(min($left, $this->options->pollTimeout));
                if (null !== $other) {
                    $this->later[] = $other;
                }
                $this->report();
            }

            return false;
        } finally {
            $this->source->resume();
        }
    }

    private function commit(Record $record): void
    {
        if (!$this->source->commit($record)) {
            $this->logger->warning('The offset after {position} is not committed; the record is delivered again and the inbox absorbs it.', ['position' => $record->position()]);
        }
    }

    /**
     * @param callable(SpanInterface): void $work
     */
    private function trace(Record $record, ?string $traceparent, ?ConsumedEvent $event, callable $work): void
    {
        $parent = TraceContextPropagator::getInstance()->extract(null === $traceparent ? [] : ['traceparent' => $traceparent]);
        $builder = Globals::tracerProvider()->getTracer('garden-manager/event-consumer')
            ->spanBuilder('process ' . $record->topic)
            ->setSpanKind(SpanKind::KIND_CONSUMER)
            ->setParent($parent)
            ->setAttribute('messaging.system', 'kafka')
            ->setAttribute('messaging.operation.type', 'process')
            ->setAttribute('messaging.operation.name', 'process')
            ->setAttribute('messaging.consumer.group.name', $this->options->group)
            ->setAttribute('messaging.destination.name', $record->topic)
            ->setAttribute('messaging.destination.partition.id', (string) $record->partition)
            ->setAttribute('messaging.kafka.offset', $record->offset);
        if (null !== $record->key) {
            $builder->setAttribute('messaging.kafka.message.key', $record->key);
        }
        if (null !== $event) {
            $builder->setAttribute('messaging.message.id', $event->id->toBase32())
                ->setAttribute('cloudevents.event_id', $event->id->toBase32())
                ->setAttribute('cloudevents.event_type', $event->type);
        }
        $span = $builder->startSpan();
        $scope = $span->activate();
        try {
            $work($span);
        } catch (Throwable $exception) {
            $span->recordException($exception);
            $span->setStatus(StatusCode::STATUS_ERROR, $exception->getMessage());

            throw $exception;
        } finally {
            $scope->detach();
            $span->end();
        }
    }

    /**
     * Exports the lag and whatever the telemetry recorded, once per metrics interval unless forced.
     */
    private function report(bool $force = false): void
    {
        $now = $this->now();
        if (!$force && null !== $this->reportedAt && $now < $this->reportedAt + $this->options->metricsInterval) {
            return;
        }
        $this->reportedAt = $now;
        $this->metrics->lag($this->source->lag());
        Telemetry::flush();
    }

    /**
     * Deletes one batch of the inbox rows past the retention, once per prune interval, or right after a full batch.
     */
    private function prune(): void
    {
        $now = $this->now();
        if (null !== $this->pruneAt && $now < $this->pruneAt) {
            return;
        }
        $before = $this->clock->now()->sub(new DateInterval(sprintf('P%dD', $this->options->inboxRetention)));
        try {
            $deleted = $this->inbox->prune($before, $this->options->pruneBatch);
        } catch (DbalException $exception) {
            $this->logger->warning('The event consumer could not prune its inbox.', ['exception' => $exception]);
            $this->pruneAt = $now + $this->options->pruneInterval;

            return;
        }
        if ($deleted > 0) {
            $this->logger->info('The event consumer deleted {count} inbox rows processed before {before}.', ['count' => $deleted, 'before' => $before->format(DATE_RFC3339)]);
        }
        $this->pruneAt = $deleted >= $this->options->pruneBatch ? $now : $now + $this->options->pruneInterval;
    }

    /**
     * @param array<string, mixed> $context
     */
    private function lost(Throwable $exception, array $context): void
    {
        if ($this->outage->failed()) {
            $this->logger->error('The event consumer lost its database connection.', [...$context, 'exception' => $exception]);
        } elseif (null !== $seconds = $this->outage->reminder()) {
            $this->logger->warning('The event consumer has been without its database connection for {seconds} s.', [...$context, 'seconds' => $seconds, 'exception' => $exception]);
        }
    }

    /**
     * @param array<string, mixed> $context
     */
    private function reconnected(array $context): void
    {
        $seconds = $this->outage->ended();
        if (null !== $seconds) {
            $this->logger->info('The event consumer reconnected to its database after {seconds} s.', [...$context, 'seconds' => $seconds]);
        }
    }

    /**
     * Whether the attempt could not reach the database.
     */
    private static function unreachable(Throwable $exception): bool
    {
        for ($cause = $exception; null !== $cause; $cause = $cause->getPrevious()) {
            if ($cause instanceof ConnectionException) {
                return true;
            }
        }

        return false;
    }

    private static function transient(Throwable $exception): bool
    {
        for ($cause = $exception; null !== $cause; $cause = $cause->getPrevious()) {
            if ($cause instanceof TransientFailure || $cause instanceof RetryableException || $cause instanceof ConnectionException) {
                return true;
            }
        }

        return false;
    }

    private function now(): int
    {
        return self::milliseconds($this->clock->now());
    }

    private static function milliseconds(DateTimeImmutable $time): int
    {
        return $time->getTimestamp() * 1000 + (int) $time->format('v');
    }
}
