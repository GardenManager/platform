<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Tests\Fixture\Consumer;

use Closure;
use GardenManager\Platform\Messaging\Consumer\ConsumedEvent;
use GardenManager\Platform\Messaging\Consumer\EventHandler;
use GardenManager\Platform\Messaging\Consumer\EventProcessor;
use OpenTelemetry\API\Trace\Span;

/**
 * Runs the outcome scripted for the attempt of an event, or handles it: an outcome throws or answers whether the
 * handler ran. It notes the aggregate version and trace id of each attempt.
 */
final class ScriptedProcessor implements EventProcessor
{
    /** @var list<Closure(ConsumedEvent, int): bool> outcomes of the next attempts, of any event */
    public array $outcomes = [];
    /** @var list<array{version: int, partition: int, offset: int, trace: string}> */
    public array $attempts = [];

    public function process(ConsumedEvent $event, EventHandler $handler): bool
    {
        $this->attempts[] = [
            'version' => $event->aggregateVersion,
            'partition' => $event->record->partition,
            'offset' => $event->record->offset,
            'trace' => Span::getCurrent()->getContext()->getTraceId(),
        ];
        $outcome = array_shift($this->outcomes);

        return null === $outcome ? true : $outcome($event, count($this->attempts));
    }

    /**
     * The offsets of the records of the attempts, in order.
     *
     * @return list<int>
     */
    public function offsets(): array
    {
        return array_column($this->attempts, 'offset');
    }
}
