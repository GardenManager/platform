<?php

declare(strict_types=1);

namespace GardenManager\Platform\Tenancy\Exception;

use GardenManager\Platform\Api\Exception\ProblemException;
use Symfony\Component\Uid\Ulid;

final class TenantDeleting extends ProblemException
{
    public static function tenant(Ulid $tenantId): self
    {
        return new self(sprintf('Tenant %s is being deleted.', $tenantId->toString()), ['tenant_id' => $tenantId->toString()]);
    }

    public function type(): string
    {
        return 'tenant-deleting';
    }

    public function title(): string
    {
        return 'Tenant being deleted';
    }

    public function status(): int
    {
        return 410;
    }
}
