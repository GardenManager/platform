<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\Exception;

use GardenManager\Platform\Api\Exception\ProblemException;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * Only an owner of the tenant or an admin of its organization makes someone an owner or a member.
 */
final class OwnershipChangeNotAllowed extends ProblemException
{
    public static function by(Uuid $actorId, Ulid $tenantId): self
    {
        return new self(
            sprintf('User %s is neither an owner of tenant %s nor an admin of its organization and changes no owner.', $actorId->toRfc4122(), $tenantId),
            ['tenant_id' => (string) $tenantId, 'actor_id' => $actorId->toRfc4122()],
        );
    }

    public function type(): string
    {
        return 'ownership-change-not-allowed';
    }

    public function title(): string
    {
        return 'Ownership change not allowed';
    }

    public function status(): int
    {
        return 403;
    }
}
