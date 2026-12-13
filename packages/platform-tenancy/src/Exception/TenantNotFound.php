<?php

declare(strict_types=1);

namespace GardenManager\Platform\Tenancy\Exception;

use GardenManager\Platform\Api\Exception\ProblemException;
use Symfony\Component\Uid\Ulid;

final class TenantNotFound extends ProblemException
{
    public static function tenant(Ulid $tenantId): self
    {
        return new self(sprintf('There is no tenant %s.', $tenantId->toString()), ['tenant_id' => $tenantId->toString()]);
    }

    public function type(): string
    {
        return 'tenant-not-found';
    }

    public function title(): string
    {
        return 'Tenant not found';
    }

    public function status(): int
    {
        return 404;
    }
}
