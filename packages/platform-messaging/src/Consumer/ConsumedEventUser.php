<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Consumer;

use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Messaging\Outbox\RepresentedUser;
use Symfony\Component\Uid\UuidV5;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The user for whom a service handles the event of the consumer: the one the event was made on behalf of, else its actor
 * when that is a user. So the events a handler causes name the user through every service they pass. Outside the handling
 * of an event, and for an event of a service alone, a service acts for nobody.
 */
final class ConsumedEventUser implements RepresentedUser, ResetInterface
{
    private const string USER = 'user:';

    private ?UuidV5 $user = null;

    public function enter(ConsumedEvent $event): void
    {
        $principal = $event->onBehalfOf ?? $event->actor;
        $this->user = str_starts_with($principal, self::USER) ? new UuidV5(substr($principal, strlen(self::USER))) : null;
    }

    public function forService(Principal $service): ?UuidV5
    {
        return $this->user;
    }

    public function reset(): void
    {
        $this->user = null;
    }
}
