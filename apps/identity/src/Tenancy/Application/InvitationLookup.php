<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application;

use GardenManager\Identity\Tenancy\Domain\Enum\InvitationStatus;
use GardenManager\Identity\Tenancy\Domain\Exception\InvitationAlreadyAccepted;
use GardenManager\Identity\Tenancy\Domain\Exception\InvitationExpired;
use GardenManager\Identity\Tenancy\Domain\Exception\InvitationNotFound;
use GardenManager\Identity\Tenancy\Domain\Exception\InvitationRevoked;
use GardenManager\Identity\Tenancy\Domain\Persistence\InvitationRepository;
use GardenManager\Identity\Tenancy\Domain\ValueObject\InvitationReference;
use GardenManager\Identity\Tenancy\Domain\ValueObject\InvitationToken;
use Psr\Clock\ClockInterface;

/**
 * Finds the invitation that a presented token may accept, from outside its tenant.
 */
final readonly class InvitationLookup
{
    public function __construct(
        private InvitationRepository $invitations,
        private ClockInterface $clock,
    ) {}

    /**
     * @throws InvitationNotFound        when no invitation has the token
     * @throws InvitationAlreadyAccepted
     * @throws InvitationRevoked
     * @throws InvitationExpired
     */
    public function acceptable(InvitationToken $token): InvitationReference
    {
        $invitation = $this->invitations->findByTokenHash($token->hash()) ?? throw InvitationNotFound::forToken();

        return match (true) {
            InvitationStatus::Accepted === $invitation->status => throw InvitationAlreadyAccepted::of($invitation),
            InvitationStatus::Revoked === $invitation->status => throw InvitationRevoked::of($invitation),
            $invitation->expiresAt <= $this->clock->now() => throw InvitationExpired::of($invitation),
            default => $invitation,
        };
    }
}
