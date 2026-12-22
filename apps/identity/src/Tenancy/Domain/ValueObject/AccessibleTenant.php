<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\ValueObject;

use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use GardenManager\Identity\Tenancy\Domain\Enum\TenantAccess;

/**
 * A tenant that a user reaches, and how: a membership wins over the admin of its organization.
 */
final readonly class AccessibleTenant
{
    public function __construct(
        public Tenant $tenant,
        public TenantAccess $access,
    ) {}
}
