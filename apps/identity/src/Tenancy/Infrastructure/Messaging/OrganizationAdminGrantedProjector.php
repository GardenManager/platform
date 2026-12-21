<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Messaging;

use GardenManager\Platform\Messaging\Consumer\AsEventHandler;
use GardenManager\Platform\Messaging\Consumer\ConsumedEvent;
use GardenManager\Platform\Messaging\Consumer\EventHandler;

/**
 * Writes the access of a new admin of an organization that the command did not write.
 */
#[AsEventHandler(OutboxTenancyEvents::ORGANIZATION_ADMIN_GRANTED)]
final readonly class OrganizationAdminGrantedProjector implements EventHandler
{
    public function __construct(
        private AccessProjector $projector,
    ) {}

    public function handle(ConsumedEvent $event): void
    {
        $this->projector->syncOrganizationOf($event);
    }
}
