<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\Exception;

use GardenManager\Platform\Api\Exception\ProblemException;
use Symfony\Component\Uid\Ulid;

final class InvitationNotFound extends ProblemException
{
    public static function withId(Ulid $tenantId, Ulid $invitationId): self
    {
        return new self(
            sprintf('Invitation %s does not exist in tenant %s.', $invitationId, $tenantId),
            ['tenant_id' => (string) $tenantId, 'invitation_id' => (string) $invitationId],
        );
    }

    /**
     * No invitation has the presented token, also when a newer link replaced it.
     */
    public static function forToken(): self
    {
        return new self('No invitation has this token; a link stops working when the invitation is sent again.');
    }

    public function type(): string
    {
        return 'invitation-not-found';
    }

    public function title(): string
    {
        return 'Invitation not found';
    }

    public function status(): int
    {
        return 404;
    }
}
