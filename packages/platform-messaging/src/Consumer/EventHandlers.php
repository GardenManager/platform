<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Consumer;

use Symfony\Contracts\Service\ServiceProviderInterface;

/**
 * The handler of each event type, from the services tagged by #[AsEventHandler].
 */
final readonly class EventHandlers
{
    public const string TAG = 'platform_messaging.event_handler';

    /**
     * @param ServiceProviderInterface<EventHandler> $handlers by event type
     */
    public function __construct(private ServiceProviderInterface $handlers) {}

    /**
     * @return list<string>
     */
    public function types(): array
    {
        $types = array_map(strval(...), array_keys($this->handlers->getProvidedServices()));
        sort($types);

        return $types;
    }

    /**
     * The handler of the type, or null when the consumer handles no event of it.
     */
    public function for(string $type): ?EventHandler
    {
        return $this->handlers->has($type) ? $this->handlers->get($type) : null;
    }
}
