<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\Enum;

/**
 * Which invitations a list shows: the open ones are pending, also once they expired, the closed ones were accepted or
 * revoked.
 */
enum InvitationState: string
{
    case Open = 'open';
    case Closed = 'closed';

    /**
     * @return non-empty-list<InvitationStatus>
     */
    public function statuses(): array
    {
        return match ($this) {
            self::Open => [InvitationStatus::Pending],
            self::Closed => [InvitationStatus::Accepted, InvitationStatus::Revoked],
        };
    }
}
