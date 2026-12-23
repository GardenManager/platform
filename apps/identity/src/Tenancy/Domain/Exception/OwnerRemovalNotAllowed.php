<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\Exception;

use GardenManager\Platform\Api\Exception\ProblemException;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * Only an owner of the tenant or an admin of its organization removes an owner.
 */
final class OwnerRemovalNotAllowed extends ProblemException
{
    public static function by(Uuid $removerId, Ulid $tenantId, Uuid $ownerId): self
    {
        return new self(
            sprintf('User %s is an owner of tenant %s; only another owner or an admin of the organization may remove them.', $ownerId->toRfc4122(), $tenantId),
            ['tenant_id' => (string) $tenantId, 'user_id' => $ownerId->toRfc4122(), 'remover_id' => $removerId->toRfc4122()],
        );
    }

    public function type(): string
    {
        return 'owner-removal-not-allowed';
    }

    public function title(): string
    {
        return 'Owner removal not allowed';
    }

    public function status(): int
    {
        return 403;
    }
}
