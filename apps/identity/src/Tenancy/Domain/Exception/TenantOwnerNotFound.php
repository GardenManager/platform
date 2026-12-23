<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\Exception;

use GardenManager\Platform\Api\Exception\ProblemException;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * The user is a member of the tenant and no owner of it.
 */
final class TenantOwnerNotFound extends ProblemException
{
    public static function of(Ulid $tenantId, Uuid $userId): self
    {
        return new self(
            sprintf('User %s is no owner of tenant %s.', $userId->toRfc4122(), $tenantId),
            ['tenant_id' => (string) $tenantId, 'user_id' => $userId->toRfc4122()],
        );
    }

    public function type(): string
    {
        return 'tenant-owner-not-found';
    }

    public function title(): string
    {
        return 'Tenant owner not found';
    }

    public function status(): int
    {
        return 404;
    }
}
