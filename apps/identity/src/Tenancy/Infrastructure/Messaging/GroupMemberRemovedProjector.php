<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Messaging;

use GardenManager\Platform\Messaging\Consumer\AsEventHandler;
use GardenManager\Platform\Messaging\Consumer\ConsumedEvent;
use GardenManager\Platform\Messaging\Consumer\EventHandler;

/**
 * Deletes the tuple of a member who left a group that a later write brought back.
 */
#[AsEventHandler(OutboxTenancyEvents::GROUP_MEMBER_REMOVED)]
final readonly class GroupMemberRemovedProjector implements EventHandler
{
    public function __construct(
        private AccessProjector $projector,
    ) {}

    public function handle(ConsumedEvent $event): void
    {
        $this->projector->syncGroupOf($event);
    }
}
