<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Tests\Fixture\Consumer;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use GardenManager\Platform\Messaging\Consumer\AsEventHandler;
use GardenManager\Platform\Messaging\Consumer\ConsumedEvent;
use GardenManager\Platform\Messaging\Consumer\EventAlreadyProcessed;
use GardenManager\Platform\Messaging\Consumer\EventHandler;
use GardenManager\Platform\Messaging\Consumer\UnprocessableEvent;
use GardenManager\Platform\Messaging\Tests\Fixture\OutboxTable;
use OpenTelemetry\API\Trace\Span;
use RuntimeException;
use stdClass;
use Symfony\Component\Uid\Ulid;

/**
 * Writes a row of consumer_sample for each event, in the tenant of the event, with the trace id it ran in. The
 * optional details of the sample steer it: reason fail-twice fails the first two attempts, transient fails the first
 * labels[0] attempts with a TransientFailure, unprocessable refuses the event, other-tenant writes into the tenant of
 * labels[0], slow takes labels[0] milliseconds, and once writes its row in a savepoint and finds the event processed
 * before when the row is there already.
 */
#[AsEventHandler(OutboxTable::TYPE)]
final class SampleHandler implements EventHandler
{
    /** @var array<string, int> by event id */
    private array $attempts = [];

    public function __construct(private readonly Connection $connection) {}

    public function handle(ConsumedEvent $event): void
    {
        $id = $event->id->toBase32();
        $attempt = $this->attempts[$id] = ($this->attempts[$id] ?? 0) + 1;
        $details = $event->data->details ?? null;
        $reason = $details instanceof stdClass && is_string($details->reason ?? null) ? $details->reason : '';
        $labels = $details instanceof stdClass && is_array($details->labels ?? null) ? $details->labels : [];
        $argument = is_string($labels[0] ?? null) ? $labels[0] : '';
        $tenant = $event->tenantId;

        if ('fail-twice' === $reason && $attempt <= 2) {
            throw new RuntimeException(sprintf('Attempt %d of the sample %s fails.', $attempt, $id));
        }
        if ('transient' === $reason && $attempt <= (int) $argument) {
            throw new SampleOutage(sprintf('Attempt %d of the sample %s meets an outage.', $attempt, $id));
        }
        if ('unprocessable' === $reason) {
            throw new UnprocessableEvent(sprintf('The sample %s is unprocessable.', $id));
        }
        if ('other-tenant' === $reason) {
            $tenant = Ulid::fromString($argument);
        }
        if ('slow' === $reason) {
            $until = microtime(true) + (int) $argument / 1000;
            while (microtime(true) < $until) {
                usleep(10_000);
            }
        }

        $row = [
            'tenant_id' => $tenant?->toRfc4122(),
            'id' => $event->id->toRfc4122(),
            'aggregate' => $event->aggregateId->toRfc4122(),
            'version' => $event->aggregateVersion,
            'trace_id' => Span::getCurrent()->getContext()->getTraceId(),
        ];
        if ('once' !== $reason) {
            $this->connection->insert('consumer_sample', $row);

            return;
        }
        try {
            $this->connection->transactional(fn(): int|string => $this->connection->insert('consumer_sample', $row));
        } catch (UniqueConstraintViolationException $exception) {
            throw new EventAlreadyProcessed(sprintf('The sample %s is written already.', $id), 0, $exception);
        }
    }
}
