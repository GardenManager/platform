<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Relay;

use DateTimeImmutable;
use Doctrine\DBAL\Exception as DbalException;
use GardenManager\Platform\Messaging\Outage\DatabaseOutage;
use GardenManager\Platform\Observability\OpenTelemetry\Telemetry;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Uid\Ulid;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Publishes the outbox of a service to Kafka while it holds the leader lock; a follower waits for the lock. A batch is
 * the unpublished events with the lowest positions. An event is marked published, and then deleted, only after the
 * broker confirmed it; after a failed report the relay stops sending the batch, waits for the reports of what it sent,
 * starts a new producer and reads the outbox again. A stopping relay waits for its outstanding reports up to the
 * shutdown timeout, marks what was confirmed and gives the lock up.
 *
 * A failure of the database ends the leadership, and the relay tries again every retry delay. It logs the loss once,
 * a reminder with the latest cause once a minute and its return once, when it reached the lock and read the backlog
 * and the pending events again. Meanwhile it exports the leader flag and the lag of the backlog it read last.
 *
 * Each send is a producer span in the trace of its event, from the send to its delivery report.
 */
final class Relay implements ResetInterface
{
    private const int SLEEP_STEP = 100;

    private bool $stopping = false;
    private bool $leading = false;
    private ?int $reportedAt = null;
    private ?Backlog $backlog = null;
    private readonly DatabaseOutage $outage;

    public function __construct(
        private readonly LeaderLock $lock,
        private readonly OutboxRepository $outbox,
        private readonly Publisher $publisher,
        private readonly RelayMetrics $metrics,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
        private readonly RelayOptions $options = new RelayOptions(),
    ) {
        $this->outage = new DatabaseOutage($clock);
    }

    /**
     * Relays until stop() is called; a signal handler calls it.
     */
    public function run(): void
    {
        try {
            while (!$this->stopping) {
                try {
                    $this->follow();
                } catch (DbalException $exception) {
                    $this->lost($exception);
                    $this->publisher->restart();
                    $this->resign();
                    $this->report();
                    $this->pause($this->options->retryDelay);
                }
            }
        } finally {
            $this->publisher->restart();
            $this->lock->release();
            if ($this->leading) {
                $this->logger->info('The outbox relay stopped and released the leader lock.');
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
        $this->outage->reset();
    }

    private function follow(): void
    {
        $acquired = $this->lock->acquire();
        $this->recover();
        if (!$acquired) {
            $this->report();
            $this->pause($this->options->lockInterval);

            return;
        }
        $this->leading = true;
        $this->logger->info('The outbox relay took the leader lock.');
        $this->report(true);
        while (!$this->stopping && $this->leading) {
            $events = $this->outbox->pending($this->options->batchSize);
            if ([] === $events) {
                $this->backlog = new Backlog(0, null);
                $this->publisher->poll();
                $this->pause($this->options->pollInterval);
            } else {
                $this->publish($events);
            }
            $this->report();
        }
    }

    /**
     * @param non-empty-list<PendingEvent> $events
     */
    private function publish(array $events): void
    {
        $reports = [];
        $refused = false;
        $abandoned = false;
        /** @var array<int, SpanInterface> $spans */
        $spans = [];
        try {
            foreach ($events as $event) {
                $span = self::sendSpan($event);
                $spans[$event->position] = $span;
                try {
                    $this->publisher->send($event);
                } catch (PublishFailed $exception) {
                    unset($spans[$event->position]);
                    $span->recordException($exception);
                    $span->setStatus(StatusCode::STATUS_ERROR, $exception->getMessage());
                    $span->end();
                    $this->logger->error('The Kafka producer refused an outbox event.', ['exception' => $exception, 'position' => $event->position, 'event_id' => $event->id, 'topic' => $event->topic]);
                    $refused = true;
                    break;
                }
                $arrived = self::reported($spans, $this->publisher->wait(0));
                $reports += $arrived;
                if ($this->stopping || self::failed($arrived)) {
                    break;
                }
            }

            while ($this->publisher->outstanding() > 0) {
                if ($this->stopping) {
                    $reports += self::reported($spans, $this->publisher->wait($this->options->shutdownTimeout));
                    $abandoned = $this->publisher->outstanding() > 0;
                    $reports += self::reported($spans, $this->publisher->abandon());
                    break;
                }
                $reports += self::reported($spans, $this->publisher->wait($this->options->waitStep));
                $this->report();
                if (!$this->leading) {
                    $abandoned = true;
                    $reports += self::reported($spans, $this->publisher->abandon());
                }
            }
        } finally {
            foreach ($spans as $span) {
                $span->setStatus(StatusCode::STATUS_ERROR, 'No delivery report');
                $span->end();
            }
        }

        $confirmed = array_keys(array_filter($reports, static fn(int $error): bool => 0 === $error));
        if ([] !== $confirmed) {
            $this->outbox->markPublished($confirmed);
            $this->outbox->deletePublished();
            $this->logger->debug('The broker confirmed {confirmed} outbox events.', ['confirmed' => count($confirmed)]);
        }
        $failures = array_filter($reports, static fn(int $error): bool => 0 !== $error);
        if ([] !== $failures) {
            ksort($failures);
            $purges = [RD_KAFKA_RESP_ERR__PURGE_QUEUE, RD_KAFKA_RESP_ERR__PURGE_INFLIGHT];
            $refusals = array_filter($failures, static fn(int $error): bool => !in_array($error, $purges, true));
            $named = [] === $refusals ? $failures : $refusals;
            $first = array_key_first($named);
            $refusedEvents = array_filter($events, static fn(PendingEvent $event): bool => isset($refusals[$event->position]));
            $firstFailed = array_find($events, static fn(PendingEvent $event): bool => $event->position === $first);
            $this->logger->warning('The broker confirmed {confirmed} of {sent} outbox events; the others stay unpublished.', [
                'confirmed' => count($confirmed),
                'sent' => count($reports),
                'errors' => array_values(array_unique(array_map(rd_kafka_err2str(...), $failures))),
                'abandoned' => $abandoned,
                'position' => $first,
                'event_id' => $firstFailed?->id,
                'topic' => $firstFailed?->topic,
                'error' => rd_kafka_err2str($named[$first]),
                'topics' => array_values(array_unique(array_map(static fn(PendingEvent $event): string => $event->topic, $refusedEvents))),
            ]);
        }
        if ($refused || [] !== $failures) {
            $this->publisher->restart();
            if (!$this->stopping) {
                $this->pause($this->options->retryDelay);
            }
        }
    }

    /**
     * A producer span of the send of $event, a child of the trace context of the command that emitted it.
     */
    private static function sendSpan(PendingEvent $event): SpanInterface
    {
        $id = Ulid::fromString($event->id)->toBase32();

        return Globals::tracerProvider()->getTracer('garden-manager/outbox-relay')
            ->spanBuilder('send ' . $event->topic)
            ->setSpanKind(SpanKind::KIND_PRODUCER)
            ->setParent(TraceContextPropagator::getInstance()->extract(['traceparent' => $event->traceparent]))
            ->setAttribute('messaging.system', 'kafka')
            ->setAttribute('messaging.operation.type', 'send')
            ->setAttribute('messaging.operation.name', 'send')
            ->setAttribute('messaging.destination.name', $event->topic)
            ->setAttribute('messaging.kafka.message.key', $event->key)
            ->setAttribute('messaging.message.id', $id)
            ->setAttribute('cloudevents.event_id', $id)
            ->startSpan();
    }

    /**
     * Ends the spans of the reported positions, failed with the error of a failed report, and returns $reports.
     *
     * @param array<int, SpanInterface> $spans
     * @param array<int, int>           $reports
     *
     * @return array<int, int>
     */
    private static function reported(array &$spans, array $reports): array
    {
        foreach ($reports as $position => $error) {
            $span = $spans[$position] ?? null;
            if (null === $span) {
                continue;
            }
            if (0 !== $error) {
                $span->setStatus(StatusCode::STATUS_ERROR, rd_kafka_err2str($error));
            }
            $span->end();
            unset($spans[$position]);
        }

        return $reports;
    }

    /**
     * @param array<int, int> $reports
     */
    private static function failed(array $reports): bool
    {
        return [] !== array_filter($reports, static fn(int $error): bool => 0 !== $error);
    }

    /**
     * Checks the lock and exports the metrics, once per metrics interval unless forced. During an outage it leaves the
     * database alone and exports the backlog it read last.
     */
    private function report(bool $force = false): void
    {
        $now = $this->clock->now();
        $milliseconds = self::milliseconds($now);
        if (!$force && null !== $this->reportedAt && $milliseconds < $this->reportedAt + $this->options->metricsInterval) {
            return;
        }
        $this->reportedAt = $milliseconds;
        if (!$this->outage->ongoing()) {
            try {
                if ($this->leading && !$this->lock->held()) {
                    $this->logger->warning('The outbox relay lost the leader lock.');
                    $this->leading = false;
                }
                $this->backlog = $this->outbox->backlog();
            } catch (DbalException $exception) {
                $this->lost($exception);
                $this->resign();
            }
        }
        $this->metrics->record($this->backlog, $this->leading, $now);
        Telemetry::flush();
    }

    /**
     * Ends an outage once the database answers the lock and both reads of the outbox again.
     */
    private function recover(): void
    {
        if (!$this->outage->ongoing()) {
            return;
        }
        $this->backlog = $this->outbox->backlog();
        $this->outbox->pending(1);
        $this->logger->info('The outbox relay reconnected to its database after {seconds} s.', ['seconds' => $this->outage->ended()]);
    }

    private function lost(DbalException $exception): void
    {
        if ($this->outage->failed()) {
            $this->logger->error('The outbox relay lost its database connection.', ['exception' => $exception]);
        } elseif (null !== $seconds = $this->outage->reminder()) {
            $this->logger->warning('The outbox relay has been without its database connection for {seconds} s.', ['seconds' => $seconds, 'exception' => $exception]);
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

    private static function milliseconds(DateTimeImmutable $time): int
    {
        return $time->getTimestamp() * 1000 + (int) $time->format('v');
    }
}
