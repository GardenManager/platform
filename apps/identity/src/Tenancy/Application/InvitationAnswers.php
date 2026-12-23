<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application;

use GardenManager\Identity\Tenancy\Domain\Entity\Invitation;

/**
 * The answers about invitations that the API keeps for repeated requests.
 */
interface InvitationAnswers
{
    /**
     * Erases the invited address from the kept answers about an invitation that the current transaction has locked and
     * closed.
     */
    public function eraseAddress(Invitation $invitation): void;
}
