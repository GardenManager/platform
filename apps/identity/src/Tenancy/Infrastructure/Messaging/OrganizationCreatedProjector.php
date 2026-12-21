<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Messaging;

use GardenManager\Platform\Messaging\Consumer\AsEventHandler;
use GardenManager\Platform\Messaging\Consumer\ConsumedEvent;
use GardenManager\Platform\Messaging\Consumer\EventHandler;

/**
 * Writes the access of the admins of a new organization that the command did not write.
 */
#[AsEventHandler(OutboxTenancyEvents::ORGANIZATION_CREATED)]
final readonly class OrganizationCreatedProjector implements EventHandler
{
    public function __construct(
        private AccessProjector $projector,
    ) {}

    public function handle(ConsumedEvent $event): void
    {
        $this->projector->syncOrganization($event->aggregateId);
    }
}
