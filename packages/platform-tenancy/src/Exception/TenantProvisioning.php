<?php

declare(strict_types=1);

namespace GardenManager\Platform\Tenancy\Exception;

use GardenManager\Platform\Api\Exception\ProblemException;
use Symfony\Component\Uid\Ulid;

final class TenantProvisioning extends ProblemException
{
    public static function tenant(Ulid $tenantId): self
    {
        return new self(sprintf('Tenant %s is still being provisioned.', $tenantId->toString()), ['tenant_id' => $tenantId->toString()]);
    }

    public function type(): string
    {
        return 'tenant-provisioning';
    }

    public function title(): string
    {
        return 'Tenant provisioning';
    }

    public function status(): int
    {
        return 409;
    }
}
