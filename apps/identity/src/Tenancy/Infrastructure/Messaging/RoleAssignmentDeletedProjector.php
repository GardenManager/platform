<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Messaging;

use GardenManager\Platform\Messaging\Consumer\AsEventHandler;
use GardenManager\Platform\Messaging\Consumer\ConsumedEvent;
use GardenManager\Platform\Messaging\Consumer\EventHandler;

/**
 * Deletes the assignee of a role that a late grant wrote again.
 */
#[AsEventHandler(OutboxTenancyEvents::ROLE_ASSIGNMENT_DELETED)]
final readonly class RoleAssignmentDeletedProjector implements EventHandler
{
    public function __construct(
        private AccessProjector $projector,
    ) {}

    public function handle(ConsumedEvent $event): void
    {
        $this->projector->syncAssignedRoleOf($event);
    }
}
