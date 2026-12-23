<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\Enum;

use Symfony\Component\Uid\Uuid;

/**
 * How a membership ended: its user left the tenant, or somebody else removed them.
 */
enum MembershipEnd: string
{
    case Left = 'left';
    case Removed = 'removed';

    public static function by(Uuid $actorId, Uuid $userId): self
    {
        return $actorId->equals($userId) ? self::Left : self::Removed;
    }
}
