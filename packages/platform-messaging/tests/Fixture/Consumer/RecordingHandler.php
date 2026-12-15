<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Tests\Fixture\Consumer;

use Doctrine\DBAL\Connection;
use GardenManager\Platform\Messaging\Consumer\ConsumedEvent;
use GardenManager\Platform\Messaging\Consumer\EventHandler;
use OpenTelemetry\API\Trace\Span;

/**
 * Writes a row of consumer_sample for each event of its type, in the tenant of the event or in none, with the trace
 * id it ran in.
 */
final readonly class RecordingHandler implements EventHandler
{
    public function __construct(private Connection $connection) {}

    public function handle(ConsumedEvent $event): void
    {
        $this->connection->insert('consumer_sample', [
            'tenant_id' => $event->tenantId?->toRfc4122(),
            'id' => $event->id->toRfc4122(),
            'aggregate' => $event->aggregateId->toRfc4122(),
            'version' => $event->aggregateVersion,
            'trace_id' => Span::getCurrent()->getContext()->getTraceId(),
        ]);
    }
}
