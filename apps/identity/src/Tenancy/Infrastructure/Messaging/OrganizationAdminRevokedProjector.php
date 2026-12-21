<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Messaging;

use GardenManager\Platform\Messaging\Consumer\AsEventHandler;
use GardenManager\Platform\Messaging\Consumer\ConsumedEvent;
use GardenManager\Platform\Messaging\Consumer\EventHandler;

/**
 * Makes the tuples of the organization what its admins grant after a revocation, which the command deleted before.
 */
#[AsEventHandler(OutboxTenancyEvents::ORGANIZATION_ADMIN_REVOKED)]
final readonly class OrganizationAdminRevokedProjector implements EventHandler
{
    public function __construct(
        private AccessProjector $projector,
    ) {}

    public function handle(ConsumedEvent $event): void
    {
        $this->projector->syncOrganizationOf($event);
    }
}
