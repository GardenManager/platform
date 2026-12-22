<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\Exception;

use GardenManager\Identity\Tenancy\Domain\Enum\InvitationStatus;
use GardenManager\Platform\Api\Exception\ProblemException;
use Symfony\Component\Uid\Ulid;

final class InvitationClosed extends ProblemException
{
    public static function of(Ulid $tenantId, Ulid $invitationId, InvitationStatus $status): self
    {
        return new self(
            sprintf('Invitation %s was %s already.', $invitationId, $status->value),
            ['tenant_id' => (string) $tenantId, 'invitation_id' => (string) $invitationId, 'status' => $status->value],
        );
    }

    public function type(): string
    {
        return 'invitation-closed';
    }

    public function title(): string
    {
        return 'Invitation closed';
    }

    public function status(): int
    {
        return 409;
    }
}
