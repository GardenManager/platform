<?php

declare(strict_types=1);

namespace GardenManager\Platform\Tenancy\Exception;

use GardenManager\Platform\Api\Exception\ProblemException;
use Symfony\Component\Uid\Ulid;

final class TenantSuspended extends ProblemException
{
    public static function tenant(Ulid $tenantId): self
    {
        return new self(sprintf('Tenant %s is suspended.', $tenantId->toString()), ['tenant_id' => $tenantId->toString()]);
    }

    public function type(): string
    {
        return 'tenant-suspended';
    }

    public function title(): string
    {
        return 'Tenant suspended';
    }

    public function status(): int
    {
        return 403;
    }
}
