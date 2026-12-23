<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\Exception;

use GardenManager\Identity\Tenancy\Domain\Entity\Membership;
use GardenManager\Platform\Api\Exception\ProblemException;
use Symfony\Component\Uid\Ulid;

final class TenantOwnersFull extends ProblemException
{
    public static function of(Ulid $tenantId): self
    {
        return new self(
            sprintf('Tenant %s has %d owners, the most a tenant takes; transfer the ownership of one of them instead.', $tenantId, Membership::MAX_OWNERS),
            ['tenant_id' => (string) $tenantId],
        );
    }

    public function type(): string
    {
        return 'tenant-owners-full';
    }

    public function title(): string
    {
        return 'Tenant owners full';
    }

    public function status(): int
    {
        return 409;
    }
}
