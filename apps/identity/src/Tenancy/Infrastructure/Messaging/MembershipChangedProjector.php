<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Messaging;

use GardenManager\Platform\Messaging\Consumer\AsEventHandler;
use GardenManager\Platform\Messaging\Consumer\ConsumedEvent;
use GardenManager\Platform\Messaging\Consumer\EventHandler;

/**
 * Makes the tuples of a membership whose role changed those of its role, where a write of the command failed.
 */
#[AsEventHandler(OutboxTenancyEvents::MEMBERSHIP_CHANGED)]
final readonly class MembershipChangedProjector implements EventHandler
{
    public function __construct(
        private AccessProjector $projector,
    ) {}

    public function handle(ConsumedEvent $event): void
    {
        $this->projector->syncTenantOf($event);
    }
}
