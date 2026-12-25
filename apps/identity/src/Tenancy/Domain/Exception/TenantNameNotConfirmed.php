<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\Exception;

use GardenManager\Platform\Api\Exception\ProblemException;
use Symfony\Component\Uid\Ulid;

/**
 * The name that confirms the deletion of a tenant is another one.
 */
final class TenantNameNotConfirmed extends ProblemException
{
    public static function of(Ulid $tenantId): self
    {
        return new self('The name given is not that of the tenant.', ['tenant_id' => $tenantId->toString()]);
    }

    public function type(): string
    {
        return 'tenant-name-not-confirmed';
    }

    public function title(): string
    {
        return 'Tenant name not confirmed';
    }

    public function status(): int
    {
        return 422;
    }
}
