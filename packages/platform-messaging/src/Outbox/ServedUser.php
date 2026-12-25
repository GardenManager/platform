<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Outbox;

use GardenManager\Platform\Cqrs\Authorization\Principal;
use Symfony\Component\Uid\UuidV5;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The user a service works for while it handles an event or runs an activity of a workflow, so that the events it causes
 * name the user. Outside of that, and for work of the service alone, it is nobody.
 */
final class ServedUser implements RepresentedUser, ResetInterface
{
    private ?UuidV5 $user = null;

    public function serve(?UuidV5 $user): void
    {
        $this->user = $user;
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
