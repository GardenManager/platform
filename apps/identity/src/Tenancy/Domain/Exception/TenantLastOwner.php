<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\Exception;

use GardenManager\Platform\Api\Exception\ProblemException;
use Symfony\Component\Uid\Ulid;

final class TenantLastOwner extends ProblemException
{
    public static function of(Ulid $tenantId, Ulid $membershipId): self
    {
        return new self(
            sprintf('The membership %s is the last owner of tenant %s; another owner has to remain.', $membershipId, $tenantId),
            ['tenant_id' => (string) $tenantId, 'membership_id' => (string) $membershipId],
        );
    }

    public function type(): string
    {
        return 'tenant-last-owner';
    }

    public function title(): string
    {
        return 'Last owner of the tenant';
    }

    public function status(): int
    {
        return 409;
    }
}
