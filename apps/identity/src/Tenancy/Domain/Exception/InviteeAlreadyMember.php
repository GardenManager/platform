<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\Exception;

use GardenManager\Platform\Api\Exception\ProblemException;
use Symfony\Component\Uid\Ulid;

/**
 * The invited address is that of a member of the tenant.
 */
final class InviteeAlreadyMember extends ProblemException
{
    public static function of(Ulid $tenantId): self
    {
        return new self('A member of the tenant has this address.', ['tenant_id' => (string) $tenantId]);
    }

    public function type(): string
    {
        return 'invitee-already-member';
    }

    public function title(): string
    {
        return 'Invitee already member';
    }

    public function status(): int
    {
        return 409;
    }
}
