<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\Exception;

use DomainException;
use Symfony\Component\Uid\Ulid;

/**
 * A step of the provisioning came for a tenant that is not, or no more, being provisioned.
 */
final class TenantNotProvisioning extends DomainException
{
    public static function withId(Ulid $tenantId): self
    {
        return new self(sprintf('Tenant %s is not being provisioned.', $tenantId));
    }
}
