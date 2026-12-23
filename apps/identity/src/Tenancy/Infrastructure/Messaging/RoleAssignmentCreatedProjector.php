<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Messaging;

use GardenManager\Platform\Messaging\Consumer\AsEventHandler;
use GardenManager\Platform\Messaging\Consumer\ConsumedEvent;
use GardenManager\Platform\Messaging\Consumer\EventHandler;

/**
 * Writes the assignee of a role that the command did not write.
 */
#[AsEventHandler(OutboxTenancyEvents::ROLE_ASSIGNMENT_CREATED)]
final readonly class RoleAssignmentCreatedProjector implements EventHandler
{
    public function __construct(
        private AccessProjector $projector,
    ) {}

    public function handle(ConsumedEvent $event): void
    {
        $this->projector->syncAssignedRoleOf($event);
    }
}
