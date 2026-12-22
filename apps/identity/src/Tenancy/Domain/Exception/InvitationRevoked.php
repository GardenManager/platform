<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\Exception;

use GardenManager\Identity\Tenancy\Domain\ValueObject\InvitationReference;
use GardenManager\Platform\Api\Exception\ProblemException;

final class InvitationRevoked extends ProblemException
{
    public static function of(InvitationReference $invitation): self
    {
        return new self(
            'The invitation of this token was revoked.',
            ['tenant_id' => (string) $invitation->tenantId, 'invitation_id' => (string) $invitation->invitationId],
        );
    }

    public function type(): string
    {
        return 'invitation-revoked';
    }

    public function title(): string
    {
        return 'Invitation revoked';
    }

    public function status(): int
    {
        return 410;
    }
}
