<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Relay;

use DateTimeImmutable;
use Doctrine\DBAL\Exception as DbalException;
use GardenManager\Platform\Observability\OpenTelemetry\Telemetry;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Publishes the outbox of a service to Kafka while it holds the leader lock; a follower waits for the lock. A batch is
 * the unpublished events with the lowest positions. An event is marked published, and then deleted, only after the
 * broker confirmed it; after a failed report the relay stops sending the batch, waits for the reports of what it sent,
 * starts a new producer and reads the outbox again. A stopping relay waits for its outstanding reports up to the
 * shutdown timeout, marks what was confirmed and gives the lock up.
 */
final class Relay implements ResetInterface
{
    private const int SLEEP_STEP = 100;

    private bool $stopping = false;
    private bool $leading = false;
    private ?int $reportedAt = null;

    public function __construct(
        private readonly LeaderLock $lock,
        private readonly OutboxRepository $outbox,
        private readonly Publisher $publisher,
        private readonly RelayMetrics $metrics,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
        private readonly RelayOptions $options = new RelayOptions(),
    ) {}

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
                    $this->logger->error('The outbox relay lost its database connection.', ['exception' => $exception]);
                    $this->publisher->restart();
                    $this->resign();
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
    }

    private function follow(): void
    {
        if (!$this->lock->acquire()) {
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
        foreach ($events as $event) {
            try {
                $this->publisher->send($event);
            } catch (PublishFailed $exception) {
                $this->logger->error('The Kafka producer refused an outbox event.', ['exception' => $exception, 'position' => $event->position, 'event_id' => $event->id, 'topic' => $event->topic]);
                $refused = true;
                break;
            }
            $arrived = $this->publisher->wait(0);
            $reports += $arrived;
            if ($this->stopping || self::failed($arrived)) {
                break;
            }
        }

        $abandoned = false;
        while ($this->publisher->outstanding() > 0) {
            if ($this->stopping) {
                $reports += $this->publisher->wait($this->options->shutdownTimeout);
                $abandoned = $this->publisher->outstanding() > 0;
                $reports += $this->publisher->abandon();
                break;
            }
            $reports += $this->publisher->wait($this->options->waitStep);
            $this->report();
            if (!$this->leading) {
                $abandoned = true;
                $reports += $this->publisher->abandon();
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
            $first = array_key_first($failures);
            $failed = array_values(array_filter($events, static fn(PendingEvent $event): bool => isset($failures[$event->position])));
            $firstFailed = array_find($failed, static fn(PendingEvent $event): bool => $event->position === $first);
            // The broker refuses a whole batch, so the record too large for it may be any of them.
            $largest = array_reduce($failed, static fn(?PendingEvent $largest, PendingEvent $event): PendingEvent => null === $largest || strlen($event->payload) > strlen($largest->payload) ? $event : $largest);
            $this->logger->warning('The broker confirmed {confirmed} of {sent} outbox events; the others stay unpublished.', [
                'confirmed' => count($confirmed),
                'sent' => count($reports),
                'errors' => array_values(array_unique(array_map(rd_kafka_err2str(...), $failures))),
                'abandoned' => $abandoned,
                'position' => $first,
                'event_id' => $firstFailed?->id,
                'topic' => $firstFailed?->topic,
                'error' => rd_kafka_err2str($failures[$first]),
                'largest_position' => $largest?->position,
                'largest_event_id' => $largest?->id,
                'largest_bytes' => null === $largest ? null : strlen($largest->payload),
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
     * @param array<int, int> $reports
     */
    private static function failed(array $reports): bool
    {
        return [] !== array_filter($reports, static fn(int $error): bool => 0 !== $error);
    }

    /**
     * Checks the lock and exports the metrics, once per metrics interval unless forced.
     */
    private function report(bool $force = false): void
    {
        $now = $this->clock->now();
        $milliseconds = self::milliseconds($now);
        if (!$force && null !== $this->reportedAt && $milliseconds < $this->reportedAt + $this->options->metricsInterval) {
            return;
        }
        $this->reportedAt = $milliseconds;
        if ($this->leading && !$this->lock->held()) {
            $this->logger->warning('The outbox relay lost the leader lock.');
            $this->leading = false;
        }
        try {
            $backlog = $this->outbox->backlog();
        } catch (DbalException $exception) {
            $this->logger->warning('The outbox relay could not read its backlog.', ['exception' => $exception]);
            $this->resign();
            $backlog = null;
        }
        $this->metrics->record($backlog, $this->leading, $now);
        Telemetry::flush();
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
