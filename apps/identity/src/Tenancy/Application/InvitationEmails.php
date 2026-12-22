<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application;

use GardenManager\Identity\Tenancy\Domain\Entity\Invitation;
use GardenManager\Identity\Tenancy\Domain\ValueObject\InvitationToken;

/**
 * Asks for the email with the link of an invitation, in the transaction of the command.
 */
interface InvitationEmails
{
    /**
     * @param string|null $senderName the display name of the user who invites or sends the invitation again
     */
    public function send(Invitation $invitation, InvitationToken $token, string $tenantName, ?string $senderName): void;
}
