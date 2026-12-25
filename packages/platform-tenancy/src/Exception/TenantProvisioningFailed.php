<?php

declare(strict_types=1);

namespace GardenManager\Platform\Tenancy\Exception;

use GardenManager\Platform\Api\Exception\ProblemException;
use Symfony\Component\Uid\Ulid;

final class TenantProvisioningFailed extends ProblemException
{
    public static function tenant(Ulid $tenantId): self
    {
        return new self(sprintf('The provisioning of tenant %s failed.', $tenantId->toString()), ['tenant_id' => $tenantId->toString()]);
    }

    public function type(): string
    {
        return 'tenant-provisioning-failed';
    }

    public function title(): string
    {
        return 'Tenant provisioning failed';
    }

    public function status(): int
    {
        return 409;
    }
}
