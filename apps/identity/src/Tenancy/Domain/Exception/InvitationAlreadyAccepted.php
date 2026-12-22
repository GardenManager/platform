<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\Exception;

use GardenManager\Identity\Tenancy\Domain\ValueObject\InvitationReference;
use GardenManager\Platform\Api\Exception\ProblemException;

final class InvitationAlreadyAccepted extends ProblemException
{
    public static function of(InvitationReference $invitation): self
    {
        return new self(
            'The invitation of this token was accepted already.',
            ['tenant_id' => (string) $invitation->tenantId, 'invitation_id' => (string) $invitation->invitationId],
        );
    }

    public function type(): string
    {
        return 'invitation-already-accepted';
    }

    public function title(): string
    {
        return 'Invitation already accepted';
    }

    public function status(): int
    {
        return 410;
    }
}
