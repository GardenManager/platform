<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Relay;

/**
 * Sends events to the broker and reports, by position, whether it confirmed each of them: 0 when it did, the error
 * of librdkafka when it did not.
 */
interface Publisher
{
    /**
     * Queues the event; its report arrives through wait() or abandon().
     *
     * @throws PublishFailed when the producer refuses the event
     */
    public function send(PendingEvent $event): void;

    /**
     * Waits up to $milliseconds for the reports of the events sent and answers those that arrived since the last call.
     *
     * @return array<int, int> the error of each report by position, 0 for a confirmed event
     */
    public function wait(int $milliseconds): array;

    /**
     * The number of events sent whose report has not arrived.
     *
     * @phpstan-impure
     */
    public function outstanding(): int;

    /**
     * Serves the log lines and errors of the producer, as wait() does, while nothing is sent.
     */
    public function poll(): void;

    /**
     * Drops the events still queued or in flight and answers the reports that arrive meanwhile. An event in flight
     * may still have reached the broker.
     *
     * @return array<int, int> the error of each report by position
     */
    public function abandon(): array;

    /**
     * Abandons what is outstanding and closes the producer; the next send opens a new one.
     */
    public function restart(): void;
}
