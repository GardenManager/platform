<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\Exception;

use GardenManager\Platform\Api\Exception\ProblemException;
use Symfony\Component\Uid\Ulid;

final class InvitationAlreadyOpen extends ProblemException
{
    public static function of(Ulid $tenantId, Ulid $invitationId): self
    {
        return new self(
            sprintf('The tenant has the open invitation %s for this address; send that one again or revoke it.', $invitationId),
            ['tenant_id' => (string) $tenantId, 'invitation_id' => (string) $invitationId],
        );
    }

    public function type(): string
    {
        return 'invitation-already-open';
    }

    public function title(): string
    {
        return 'Invitation already open';
    }

    public function status(): int
    {
        return 409;
    }
}
